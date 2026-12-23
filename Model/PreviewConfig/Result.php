<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model\PreviewConfig;

class Result
{
    /**
     * @param string $content The new file content
     * @param array<string, array<string, string|array<string, string>>> $options Preview options written, by widget ID
     * @param string[] $dropped References left out because Page Builder Widget 2.0 removed what they point to
     */
    public function __construct(
        public readonly string $content,
        public readonly array $options,
        public readonly array $dropped
    ) {
    }
}
