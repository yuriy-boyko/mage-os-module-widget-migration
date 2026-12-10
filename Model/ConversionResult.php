<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model;

class ConversionResult
{
    /**
     * @param string $content Content after the conversion
     * @param int $converted Number of widget elements created
     * @param int $skipped Number of widget directives left as they are (mixed content, no Page Builder element)
     */
    public function __construct(
        public readonly string $content,
        public readonly int $converted,
        public readonly int $skipped
    ) {
    }

    public function isChanged(): bool
    {
        return $this->converted > 0;
    }
}
