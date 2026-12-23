<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Console\Command;

use MageOS\WidgetMigration\Model\BackupRepository;
use MageOS\WidgetMigration\Model\ContentStorage;
use MageOS\WidgetMigration\Model\Migrator;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class MigrateWidgetsCommand extends Command
{
    private const OPTION_TYPE = 'type';
    private const OPTION_ID = 'id';
    private const OPTION_APPLY = 'apply';
    private const OPTION_SPLIT_TEXT = 'split-text';
    private const OPTION_RESTORE = 'restore';
    private const OPTION_LIST_BACKUPS = 'list-backups';
    private const OPTION_PURGE_BACKUPS = 'purge-backups';
    private const OPTION_FORCE = 'force';

    public function __construct(
        private readonly Migrator $migrator,
        private readonly BackupRepository $backups,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('mageos:widget:migrate-to-elements')
            ->setDescription(
                'Convert {{widget}} directives in Page Builder text elements into CMS Widget elements (dry run by default)'
            )
            ->addOption(
                self::OPTION_TYPE,
                null,
                InputOption::VALUE_REQUIRED,
                'cms_page, cms_block or catalog_category, i.e. category descriptions (default: all; required with --id)'
            )
            ->addOption(
                self::OPTION_ID,
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Only this page, block or category ID (repeatable, needs --type)'
            )
            ->addOption(self::OPTION_APPLY, null, InputOption::VALUE_NONE, 'Write the changes (backup is saved first)')
            ->addOption(
                self::OPTION_SPLIT_TEXT,
                null,
                InputOption::VALUE_NONE,
                'Also split text elements that hold widgets next to other content (drops blank paragraphs between them)'
            )
            ->addOption(
                self::OPTION_RESTORE,
                null,
                InputOption::VALUE_REQUIRED,
                'Restore the content saved by the given run ID (combine with --type and --id to restore only some)'
            )
            ->addOption(self::OPTION_LIST_BACKUPS, null, InputOption::VALUE_NONE, 'List the runs that have backups')
            ->addOption(
                self::OPTION_PURGE_BACKUPS,
                null,
                InputOption::VALUE_REQUIRED,
                'Delete the backups of a run ID, or of all runs with "all" (needs --force)'
            )
            ->addOption(self::OPTION_FORCE, null, InputOption::VALUE_NONE, 'Confirm --purge-backups=all');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $restore = $input->getOption(self::OPTION_RESTORE);
        $purge = $input->getOption(self::OPTION_PURGE_BACKUPS);
        $list = (bool) $input->getOption(self::OPTION_LIST_BACKUPS);
        $apply = (bool) $input->getOption(self::OPTION_APPLY);
        $type = $input->getOption(self::OPTION_TYPE);
        $rawIds = (array) $input->getOption(self::OPTION_ID);

        $modes = (int) ($restore !== null) + (int) ($purge !== null) + (int) $list;
        if ($modes > 1 || ($modes === 1 && $apply)) {
            return $this->fail($output, '--restore, --list-backups, --purge-backups and --apply cannot be combined.');
        }
        $splitText = (bool) $input->getOption(self::OPTION_SPLIT_TEXT);
        if ($modes === 1 && $splitText) {
            return $this->fail($output, '--split-text only applies to a migration.');
        }
        if (($restore === '') || ($purge === '')) {
            return $this->fail($output, 'A run ID is required (or "all" for --purge-backups).');
        }
        if (($list || $purge !== null) && ($type !== null || $rawIds)) {
            return $this->fail($output, '--type and --id do not apply to --list-backups and --purge-backups.');
        }

        if ($list) {
            return $this->listBackups($output);
        }
        if ($purge !== null) {
            return $this->purge($input, $output, (string) $purge);
        }

        if ($type !== null && !in_array($type, ContentStorage::getTypes(), true)) {
            return $this->fail(
                $output,
                sprintf('--type must be one of: %s.', implode(', ', ContentStorage::getTypes()))
            );
        }
        $ids = [];
        foreach ($rawIds as $rawId) {
            if (!is_string($rawId) || !preg_match('/^[1-9][0-9]*$/', $rawId)) {
                return $this->fail($output, sprintf('--id must be a positive integer, "%s" given.', (string) $rawId));
            }
            $ids[] = (int) $rawId;
        }
        if ($ids && $type === null) {
            return $this->fail($output, '--id needs --type: the same ID exists in pages, blocks and categories.');
        }
        $types = $type !== null ? [$type] : ContentStorage::getTypes();

        if ($restore !== null) {
            return $this->render($output, $this->migrator->restore((string) $restore, $types, $ids), false);
        }

        $runId = $this->migrator->generateRunId();
        $report = $this->migrator->migrate($types, $ids, $apply, $runId, $splitText);
        $exit = $this->render($output, $report, true);

        if (!$apply) {
            $output->writeln('<comment>Dry run: nothing was written. Use --apply to migrate.</comment>');
        } elseif (array_filter($report, static fn (array $r): bool => $r['status'] === Migrator::STATUS_CHANGED)) {
            $output->writeln(sprintf('Run ID: <info>%s</info>', $runId));
            $output->writeln(sprintf('To undo: bin/magento %s --restore=%s', $this->getName(), $runId));
        }

        return $exit;
    }

    private function purge(InputInterface $input, OutputInterface $output, string $runId): int
    {
        if ($runId === 'all' && !$input->getOption(self::OPTION_FORCE)) {
            return $this->fail($output, '--purge-backups=all deletes every backup and cannot be undone: add --force.');
        }
        $count = $this->backups->purge($runId === 'all' ? null : $runId);
        $output->writeln(sprintf('Deleted %d backup row(s).', $count));

        return Cli::RETURN_SUCCESS;
    }

    /**
     * @param array<int, array<string, mixed>> $report
     */
    private function render(OutputInterface $output, array $report, bool $migration): int
    {
        if (!$report) {
            $output->writeln('Nothing to do.');

            return Cli::RETURN_SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders($migration
            ? ['Type', 'ID', 'Store', 'Identifier', 'Status', 'Elements created', 'Directives left as is', 'Message']
            : ['Type', 'ID', 'Store', 'Identifier', 'Status', 'Message']);
        $failed = false;
        foreach ($report as $row) {
            $failed = $failed || $row['status'] === Migrator::STATUS_ERROR;
            $cells = [$row['type'], $row['id'], $row['store'], $row['label'], $row['status']];
            if ($migration) {
                $cells[] = $row['converted'];
                $cells[] = $row['skipped'];
            }
            $cells[] = $row['message'];
            $table->addRow(array_map($this->clean(...), $cells));
        }
        $table->render();

        return $failed ? Cli::RETURN_FAILURE : Cli::RETURN_SUCCESS;
    }

    private function listBackups(OutputInterface $output): int
    {
        $runs = $this->backups->listRuns();
        if (!$runs) {
            $output->writeln('No backups.');

            return Cli::RETURN_SUCCESS;
        }
        $table = new Table($output);
        $table->setHeaders(['Run ID', 'Items', 'Created at']);
        foreach ($runs as $run) {
            $table->addRow(array_map($this->clean(...), [$run['run_id'], $run['items'], $run['created_at']]));
        }
        $table->render();

        return Cli::RETURN_SUCCESS;
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln('<error>' . OutputFormatter::escape($message) . '</error>');

        return Cli::RETURN_FAILURE;
    }

    /**
     * Values come from the database (identifiers, names, exception messages): drop control characters, so they
     * cannot drive the terminal, and escape the console's own formatting tags.
     */
    private function clean(mixed $value): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value) ?? '';

        return OutputFormatter::escape($text);
    }
}
