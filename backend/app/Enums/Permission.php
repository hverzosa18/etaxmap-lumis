<?php

namespace App\Enums;

/**
 * Actions a role can be allowed (ADR 0003). The role × action matrix is in matrix() and is
 * written to the database by RolesSeeder. The platform super admin passes every check.
 */
enum Permission: string
{
    case ManageLguSettings = 'lgu.settings.manage';
    case ManageUsers = 'users.manage';
    case ViewAuditLog = 'audit.view';
    case ViewBarangays = 'barangays.view';
    case ManageBarangays = 'barangays.manage';
    case ViewParcels = 'parcels.view';
    case EditParcelDetails = 'parcels.edit';
    case EditParcelGeometry = 'parcels.geometry.edit';
    case RunImports = 'imports.run';
    case AssignPins = 'pins.assign';
    case ApprovePinOverrides = 'pins.override.approve';
    case RetireParcels = 'parcels.retire';
    case EditBuildings = 'buildings.edit';
    case EditMachinery = 'machinery.edit';
    case EditBusinesses = 'businesses.edit';
    case ManageDocuments = 'documents.manage';
    case PrepareFaas = 'faas.prepare';
    case ApproveFaas = 'faas.approve';
    case ViewTaxStatus = 'tax.view';
    case ViewReports = 'reports.view';
    case CollectFieldData = 'field.collect';

    /**
     * Which roles hold each permission.
     *
     * @return array<string, list<Role>>
     */
    public static function matrix(): array
    {
        $everyone = Role::cases();

        return [
            self::ManageLguSettings->value => [Role::SystemAdmin],
            self::ManageUsers->value => [Role::SystemAdmin],
            self::ViewAuditLog->value => [Role::SystemAdmin, Role::Assessor],
            self::ViewBarangays->value => $everyone,
            self::ManageBarangays->value => [Role::SystemAdmin],
            self::ViewParcels->value => $everyone,
            self::EditParcelDetails->value => [Role::Assessor, Role::TaxMapper, Role::Encoder],
            self::EditParcelGeometry->value => [Role::Assessor, Role::TaxMapper],
            self::RunImports->value => [Role::SystemAdmin, Role::TaxMapper],
            self::AssignPins->value => [Role::Assessor, Role::TaxMapper],
            self::ApprovePinOverrides->value => [Role::Assessor],
            // Taking a parcel off the map on its own, e.g. a duplicate (it keeps its record and PIN).
            self::RetireParcels->value => [Role::Assessor],
            // Buildings and their photos (plan Days 56-60).
            self::EditBuildings->value => [Role::Assessor, Role::Appraiser, Role::TaxMapper, Role::Encoder],
            // Machinery, one by one or from a spreadsheet (plan Days 61-64).
            self::EditMachinery->value => [Role::Assessor, Role::Appraiser, Role::TaxMapper, Role::Encoder],
            // Businesses, by hand or from the BPLS (plan Days 66-69).
            self::EditBusinesses->value => [Role::Assessor, Role::TaxMapper, Role::Encoder],
            // Documents about a parcel: titles, deeds, plans (plan Day 71).
            self::ManageDocuments->value => [Role::Assessor, Role::Appraiser, Role::TaxMapper, Role::Encoder],
            self::PrepareFaas->value => [Role::Assessor, Role::Appraiser],
            self::ApproveFaas->value => [Role::Assessor],
            self::ViewTaxStatus->value => [Role::Assessor, Role::Treasurer],
            self::ViewReports->value => [Role::SystemAdmin, Role::Assessor, Role::Appraiser, Role::TaxMapper, Role::Encoder, Role::Treasurer, Role::Viewer],
            self::CollectFieldData->value => [Role::TaxMapper, Role::FieldStaff],
        ];
    }

    /** What the permission lets a role do, in plain words (LGU Settings, docs/roles.md). */
    public function label(): string
    {
        return match ($this) {
            self::ManageLguSettings => 'Change LGU settings and integration keys',
            self::ManageUsers => 'Add users, set their roles and passwords',
            self::ViewAuditLog => 'Read the audit log and recent activity',
            self::ViewBarangays => 'See barangays',
            self::ManageBarangays => 'Add barangays and their outlines',
            self::ViewParcels => 'See parcels, owners, buildings, machinery, businesses and documents',
            self::EditParcelDetails => 'Change parcel details and owners',
            self::EditParcelGeometry => 'Draw, split and merge parcels; sections',
            self::RunImports => 'Import tax maps and data; map scans',
            self::AssignPins => 'Assign PINs',
            self::ApprovePinOverrides => 'Approve PIN requests',
            self::RetireParcels => 'Retire and restore a parcel on its own',
            self::EditBuildings => 'Record buildings and their photos',
            self::EditMachinery => 'Record and import machinery',
            self::EditBusinesses => 'Record, link and import businesses',
            self::ManageDocuments => 'Add and remove parcel documents',
            self::PrepareFaas => 'Prepare FAAS (Phase 5)',
            self::ApproveFaas => 'Approve FAAS (Phase 5)',
            self::ViewTaxStatus => 'See tax payment status',
            self::ViewReports => 'See reports and export the inventory',
            self::CollectFieldData => 'Collect data in the field app (Phase 6)',
        };
    }

    /** @return list<self> */
    public static function forRole(Role $role): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $p) => in_array($role, self::matrix()[$p->value], true),
        ));
    }
}
