<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model\PreviewConfig;

use DOMDocument;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Config\Dom;
use Magento\Widget\Model\Config\SchemaLocator;
use RuntimeException;
use Throwable;

/**
 * Converts the etc/widget.xml files of the installed modules and themes. Files in vendor/ are reported, never written.
 */
class Migrator
{
    public const STATUS_CHANGED = 'changed';
    public const STATUS_VENDOR = 'in vendor';
    public const STATUS_ERROR = 'error';

    public function __construct(
        private readonly ComponentRegistrarInterface $registrar,
        private readonly DirectoryList $directoryList,
        private readonly XmlConverter $converter,
        private readonly AssetChecker $assetChecker,
        private readonly SchemaLocator $schemaLocator
    ) {
    }

    /**
     * Whether the installed Page Builder Widget reads the new syntax (2.0 or later)
     */
    public function isNewSyntaxSupported(): bool
    {
        $path = $this->registrar->getPath(ComponentRegistrar::MODULE, 'MageOS_PageBuilderWidget');

        return $path !== null && is_file($path . '/Block/Adminhtml/Widget/PreviewOptions.php');
    }

    /**
     * @param string[] $modules Only these components (Vendor_Module), all when empty
     * @return string[] The names that are not installed
     */
    public function getUnknown(array $modules): array
    {
        return array_values(array_diff($modules, array_keys($this->getComponents())));
    }

    /**
     * @param string[] $modules Only these components (Vendor_Module), all when empty
     * @return array<int, array{component: string, file: string, widgets: int, status: string, message: string, notes: string[]}>
     */
    public function migrate(array $modules, bool $apply): array
    {
        $report = [];
        $root = (string) realpath($this->directoryList->getRoot());
        foreach ($this->getComponents() as $name => $path) {
            $file = realpath($path . '/etc/widget.xml');
            if ($file === false || ($modules && !in_array($name, $modules, true))) {
                continue;
            }
            $row = [
                'component' => (string) $name,
                'file' => str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file,
                'widgets' => 0,
                'status' => self::STATUS_CHANGED,
                'message' => '',
                'notes' => [],
            ];
            try {
                $content = file_get_contents($file);
                if ($content === false) {
                    throw new RuntimeException('The file cannot be read');
                }
                $result = $this->converter->convert($content);
                if ($result === null) {
                    continue;
                }
                $row['widgets'] = count($result->options);
                $row['notes'] = array_merge(
                    array_map(
                        static fn (string $entry): string => $entry . ' left out: Page Builder Widget 2.0 removed it',
                        $result->dropped
                    ),
                    $this->assetChecker->check($result->options)
                );
                $this->validate($result->content);
                if (str_starts_with($file, $root . '/vendor/')) {
                    $row['status'] = self::STATUS_VENDOR;
                    $row['message'] = 'Not written: change it in the package\'s own repository';
                } elseif ($apply) {
                    $this->write($file, $result->content);
                }
            } catch (Throwable $e) {
                $row['status'] = self::STATUS_ERROR;
                $row['message'] = $e->getMessage();
            }
            $report[] = $row;
        }

        return $report;
    }

    /**
     * @return array<string, string> Paths of modules and themes by name
     */
    private function getComponents(): array
    {
        return $this->registrar->getPaths(ComponentRegistrar::MODULE)
            + $this->registrar->getPaths(ComponentRegistrar::THEME);
    }

    /**
     * Checks the new content against Magento's own widget schema
     */
    private function validate(string $content): void
    {
        $document = new DOMDocument();
        $document->loadXML($content, LIBXML_NONET);
        $errors = Dom::validateDomDocument($document, (string) $this->schemaLocator->getPerFileSchema());
        if ($errors) {
            throw new RuntimeException(
                'Magento\'s widget schema rejects the converted file: ' . trim(implode(' ', $errors))
            );
        }
    }

    private function write(string $file, string $content): void
    {
        // phpcs:ignore Generic.PHP.NoSilencedErrors
        if (!is_writable($file) || @file_put_contents($file, $content, LOCK_EX) !== strlen($content)) {
            throw new RuntimeException('The file could not be written');
        }
    }
}
