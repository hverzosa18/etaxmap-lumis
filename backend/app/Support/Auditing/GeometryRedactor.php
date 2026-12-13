<?php

namespace App\Support\Auditing;

use OwenIt\Auditing\Contracts\AttributeRedactor;

/**
 * Keeps raw coordinates out of the audit log: a shape is recorded as "shape" or null.
 * Parcel::transformAudit then adds the area, which people can actually compare.
 */
class GeometryRedactor implements AttributeRedactor
{
    public static function redact($value): string
    {
        return $value === null ? '' : 'shape';
    }
}
