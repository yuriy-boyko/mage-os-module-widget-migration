<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model\PreviewConfig;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\View\Element\BlockInterface;
use Magento\Backend\Block\Template as BackendTemplate;
use Throwable;

/**
 * Previews were rendered in the admin in 1.x and are rendered by the storefront in 2.0. Finds the preview files and
 * classes that still belong to the admin: they need a developer.
 */
class AssetChecker
{
    public function __construct(
        private readonly ComponentRegistrarInterface $registrar
    ) {
    }

    /**
     * @param array<string, array<string, string|array<string, string>>> $optionsByWidget
     * @return string[]
     */
    public function check(array $optionsByWidget): array
    {
        $notes = [];
        foreach ($optionsByWidget as $options) {
            foreach ((array) ($options['templates'] ?? []) as $template) {
                $notes[] = $this->checkFile($template, 'templates');
            }
            foreach (['css', 'js'] as $type) {
                if (isset($options[$type]) && is_string($options[$type])) {
                    $notes[] = $this->checkFile($options[$type], 'web', $type);
                }
            }
            if (isset($options['block']) && is_string($options['block'])) {
                $notes[] = $this->checkClass($options['block'], true);
            }
            foreach ((array) ($options['objects'] ?? []) as $class) {
                $notes[] = $this->checkClass($class, false);
            }
        }

        return array_values(array_unique(array_filter($notes)));
    }

    private function checkFile(string $reference, string $directory, string $extension = ''): ?string
    {
        // Vendor_Module::path, or the RequireJS form Vendor_Module/path
        if (!preg_match('~^(\w+_\w+)(?:::|/)(.+)$~', $reference, $match)) {
            return sprintf('%s: has no module name, check that the storefront finds it', $reference);
        }
        [, $module, $file] = $match;
        $path = $this->registrar->getPath(ComponentRegistrar::MODULE, $module);
        if ($path === null) {
            return sprintf('%s: module %s is not installed', $reference, $module);
        }
        $names = [$file];
        if ($extension !== '' && !str_ends_with($file, '.' . $extension)) {
            $names[] = $file . '.' . $extension;
        }
        if ($extension === 'css') {
            $names[] = preg_replace('~\.css$~', '.less', $file);
        }
        foreach (['frontend', 'base', 'adminhtml'] as $area) {
            foreach ($names as $name) {
                if (!is_file(sprintf('%s/view/%s/%s/%s', $path, $area, $directory, $name))) {
                    continue;
                }

                return $area !== 'adminhtml' ? null : sprintf(
                    '%s: is an admin file. Move view/adminhtml/%s/%s to view/frontend and make it work on the'
                    . ' storefront, or remove the option if the real template previews well',
                    $reference,
                    $directory,
                    $name
                );
            }
        }

        return sprintf('%s: file not found in module %s (a theme may have it)', $reference, $module);
    }

    private function checkClass(string $class, bool $isBlock): ?string
    {
        try {
            if (!class_exists($class)) {
                return sprintf('%s: class not found (ignore this for a virtual type)', $class);
            }
            if ($isBlock && !is_a($class, BlockInterface::class, true)) {
                return sprintf('%s: is not a block', $class);
            }
            if (is_a($class, BackendTemplate::class, true)) {
                return sprintf('%s: is an admin block, the storefront needs a frontend one', $class);
            }
        } catch (Throwable $e) {
            return sprintf('%s: could not be loaded (%s)', $class, $e->getMessage());
        }

        return null;
    }
}
