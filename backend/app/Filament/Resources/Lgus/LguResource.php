<?php

namespace App\Filament\Resources\Lgus;

use App\Filament\Resources\Lgus\Pages\CreateLgu;
use App\Filament\Resources\Lgus\Pages\EditLgu;
use App\Filament\Resources\Lgus\Pages\ListLgus;
use App\Models\Lgu;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Platform super admins create and edit LGUs (plan Day 6). LGUs are never deleted here. */
class LguResource extends Resource
{
    protected static ?string $model = Lgu::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static ?string $modelLabel = 'LGU';

    protected static ?string $pluralModelLabel = 'LGUs';

    protected static ?string $recordTitleAttribute = 'name';

    public const TYPES = [
        'Municipality' => 'Municipality',
        'Component city' => 'Component city',
        'Independent component city' => 'Independent component city',
        'Highly urbanized city' => 'Highly urbanized city',
        'Province' => 'Province',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Profile')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(255)->placeholder('e.g. City of San Juan'),
                Select::make('type')->options(self::TYPES)->required(),
                TextInput::make('region')->required()->maxLength(255),
                TextInput::make('province')->maxLength(255)->helperText('Leave empty for Metro Manila cities and for provinces.'),
                TextInput::make('income_class')->maxLength(20)->placeholder('e.g. 1st'),
                TextInput::make('office_name')->label('Assessor\'s office')->maxLength(255)->placeholder('e.g. Office of the City Assessor'),
            ]),
            Section::make('Codes')->columns(2)->schema([
                TextInput::make('psgc_code')->label('PSGC code')->required()->length(10)->regex('/^\d{10}$/')
                    ->unique(ignoreRecord: true)->helperText('10 digits, from the PSA PSGC.'),
                TextInput::make('correspondence_code')->label('Old 9-digit PSGC')->length(9)->regex('/^\d{9}$/'),
                TextInput::make('pin_format')->label('PIN format')->maxLength(50)->placeholder('PPP-MM-BBB-SS-NNN')
                    ->helperText('Confirm against one of the LGU\'s own Tax Declarations.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->weight('bold'),
                TextColumn::make('type')->sortable(),
                TextColumn::make('region')->sortable()->toggleable(),
                TextColumn::make('province')->placeholder('—')->toggleable(),
                TextColumn::make('psgc_code')->label('PSGC')->fontFamily('mono')->searchable(),
                TextColumn::make('barangays_count')->counts('barangays')->label('Barangays')->numeric(),
                TextColumn::make('users_count')->counts('users')->label('Users')->numeric(),
            ])
            ->filters([SelectFilter::make('type')->options(self::TYPES)])
            ->recordActions([EditAction::make()])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLgus::route('/'),
            'create' => CreateLgu::route('/create'),
            'edit' => EditLgu::route('/{record}/edit'),
        ];
    }
}
