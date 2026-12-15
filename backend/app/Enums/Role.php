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

    /** Who the role is for (plan Day 74 role review; docs/roles.md). */
    public function description(): string
    {
        return match ($this) {
            self::SystemAdmin => 'Sets up the LGU: settings, users, barangays, imports, integrations. Does not edit parcels.',
            self::Assessor => 'Head of the assessment office: everything about parcels, approves PIN requests and FAAS.',
            self::Appraiser => 'Values property: buildings, machinery, documents and FAAS; does not change parcel details.',
            self::TaxMapper => 'Keeps the tax map: draws parcels, assigns PINs, imports maps, records what is on parcels.',
            self::Encoder => 'Enters records: parcel details, owners, buildings, machinery, businesses, documents.',
            self::Treasurer => 'Treasury office: sees parcels, tax payment status and reports.',
            self::Viewer => 'Read-only: other offices (planning, engineering, BPLO) and auditors.',
            self::FieldStaff => 'Field inspectors using the field app; sees parcels.',
        };
    }
}
