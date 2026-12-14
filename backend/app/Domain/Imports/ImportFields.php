<?php

namespace App\Domain\Imports;

use App\Models\ParcelImport;
use Illuminate\Support\Str;

/**
 * The parcel fields a file's columns can be mapped to (plan Day 42), with the column names
 * commonly used for each in tax maps, assessment rolls and CAD drawings.
 */
final class ImportFields
{
    /** field => [label, column names that suggest it] */
    public const FIELDS = [
        'pin' => ['PIN', ['pin', 'pin_code', 'pinno', 'pin_no', 'property_index_number', 'propertyindexno', 'arp_pin', 'pin_number']],
        'barangay' => ['Barangay', ['barangay', 'brgy', 'brgy_name', 'barangay_name', 'brgyname', 'bgy', 'adm4_en']],
        'section' => ['Section', ['section', 'section_code', 'sec', 'section_no', 'sect']],
        'lot_no' => ['Lot no.', ['lot', 'lot_no', 'lotno', 'lot_number', 'label_inside']],
        'block_no' => ['Block no.', ['block', 'block_no', 'blk', 'blk_no', 'blockno']],
        'survey_no' => ['Survey no.', ['survey', 'survey_no', 'psd', 'surveyno', 'plan_no', 'cad_no']],
        'title_no' => ['Title no. (OCT/TCT)', ['title', 'title_no', 'tct', 'tct_no', 'oct', 'oct_no', 'titleno']],
        'owner' => ['Declared owner', ['owner', 'owner_name', 'declared_owner', 'ownername', 'name_of_owner']],
        'classification' => ['Classification', ['class', 'classification', 'actual_use', 'kind', 'land_use', 'landuse']],
        'titled_area' => ['Titled area (m²)', ['area', 'titled_area', 'area_sqm', 'lot_area', 'area_sq_m', 'sqm']],
        'remarks' => ['Remarks', ['remarks', 'remark', 'notes', 'note', 'description']],
    ];

    /** Fields an attribute import can change; it finds parcels by PIN or lot no. */
    public const ATTRIBUTE_FIELDS = ['pin', 'barangay', 'lot_no', 'block_no', 'survey_no', 'title_no', 'owner', 'classification', 'titled_area', 'remarks'];

    /** @return list<string> */
    public static function forKind(string $kind): array
    {
        return $kind === ParcelImport::ATTRIBUTES ? self::ATTRIBUTE_FIELDS : array_keys(self::FIELDS);
    }

    public static function label(string $field): string
    {
        return self::FIELDS[$field][0] ?? $field;
    }

    /**
     * A first guess at the mapping from the column names; each column is used once.
     *
     * @param  list<array{name: string, samples: list<string>}>  $columns
     * @return array<string, string> field => column
     */
    public static function guess(string $kind, array $columns): array
    {
        $byKey = [];
        foreach ($columns as $c) {
            $byKey[self::key($c['name'])] ??= $c['name'];
        }
        $mapping = [];
        $used = [];
        foreach (self::forKind($kind) as $field) {
            foreach (self::FIELDS[$field][1] as $name) {
                $column = $byKey[self::key($name)] ?? null;
                if ($column !== null && ! isset($used[$column])) {
                    $mapping[$field] = $column;
                    $used[$column] = true;
                    break;
                }
            }
        }

        return $mapping;
    }

    private static function key(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($name))) ?? '';
    }
}
