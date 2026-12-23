<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model\PreviewConfig;

use RuntimeException;

/**
 * The file has something the converter does not handle: it must be converted by hand
 */
class ConversionException extends RuntimeException
{
}
