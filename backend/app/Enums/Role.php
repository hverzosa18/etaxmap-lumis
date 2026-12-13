<?php

namespace App\Enums;

/**
 * Roles a user can hold within their LGU (ADR 0003). The platform super admin is not a
 * role: it is the users.is_super_admin flag and is not tied to any LGU.
 */
enum Role: string
{
    case SystemAdmin = 'system_admin';
    case Assessor = 'assessor';
    case Appraiser = 'appraiser';
    case TaxMapper = 'tax_mapper';
    case Encoder = 'encoder';
    case Treasurer = 'treasurer';
    case Viewer = 'viewer';
    case FieldStaff = 'field_staff';

    public function label(): string
    {
        return match ($this) {
            self::SystemAdmin => 'System Admin',
            self::Assessor => 'Assessor',
            self::Appraiser => 'Appraiser',
            self::TaxMapper => 'Tax Mapper',
            self::Encoder => 'Encoder',
            self::Treasurer => 'Treasurer',
            self::Viewer => 'Viewer',
            self::FieldStaff => 'Field Staff',
        };
    }
}
