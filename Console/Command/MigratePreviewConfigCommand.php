<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Console\Command;

use MageOS\WidgetMigration\Model\PreviewConfig\Migrator;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class MigratePreviewConfigCommand extends Command
{
    private const OPTION_MODULE = 'module';
    private const OPTION_APPLY = 'apply';

    public function __construct(
        private readonly Migrator $migrator,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('mageos:widget:migrate-preview-config')
            ->setDescription(
                'Convert the preview options in widget.xml files from Page Builder Widget 1.x to 2.0 (dry run by default)'
            )
            ->addOption(
                self::OPTION_MODULE,
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Only this module, e.g. Vendor_Module (repeatable, default: all modules and themes)'
            )
            ->addOption(self::OPTION_APPLY, null, InputOption::VALUE_NONE, 'Write the files (never those in vendor/)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $modules = array_map('strval', (array) $input->getOption(self::OPTION_MODULE));
        $apply = (bool) $input->getOption(self::OPTION_APPLY);

        $unknown = $this->migrator->getUnknown($modules);
        if ($unknown) {
            return $this->fail($output, sprintf('Not installed: %s.', implode(', ', $unknown)));
        }
        if ($apply && !$this->migrator->isNewSyntaxSupported()) {
            return $this->fail(
                $output,
                'mage-os/module-page-builder-widget 2.0 or later is not installed, and older versions do not read the'
                . ' new syntax. Update it first; a dry run works without it.'
            );
        }

        $report = $this->migrator->migrate($modules, $apply);
        if (!$report) {
            $output->writeln('Nothing to do: no widget.xml uses the old preview syntax.');

            return Cli::RETURN_SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Component', 'File', 'Widgets with options', 'Status', 'Message']);
        $statuses = [];
        $notes = [];
        foreach ($report as $row) {
            $statuses[$row['status']] = true;
            $table->addRow(array_map(
                $this->clean(...),
                [$row['component'], $row['file'], $row['widgets'], $row['status'], $row['message']]
            ));
            foreach ($row['notes'] as $note) {
                $notes[] = $row['component'] . ': ' . $note;
            }
        }
        $table->render();

        if ($notes) {
            $output->writeln('<comment>To check by hand:</comment>');
            foreach ($notes as $note) {
                $output->writeln(' - ' . $this->clean($note));
            }
        }
        if (!$apply) {
            $output->writeln('<comment>Dry run: nothing was written. Use --apply to change the files.</comment>');
        } elseif (isset($statuses[Migrator::STATUS_CHANGED])) {
            $output->writeln('Review the files with "git diff", then run: bin/magento cache:clean config');
        }

        return isset($statuses[Migrator::STATUS_ERROR]) ? Cli::RETURN_FAILURE : Cli::RETURN_SUCCESS;
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln('<error>' . OutputFormatter::escape($message) . '</error>');

        return Cli::RETURN_FAILURE;
    }

    /**
     * Drops control characters and escapes the console's own formatting tags
     */
    private function clean(mixed $value): string
    {
        return OutputFormatter::escape(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value) ?? '');
    }
}
