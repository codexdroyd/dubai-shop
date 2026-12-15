<?php

namespace App\\Filament\\Resources\\PosCashDenominations;

use App\\Filament\\Resources\\PosCashDenominations\\Pages\\CreatePosCashDenomination;
use App\\Filament\\Resources\\PosCashDenominations\\Pages\\EditPosCashDenomination;
use App\\Filament\\Resources\\PosCashDenominations\\Pages\\ListPosCashDenominations;
use App\\Models\\PosCashDenomination;
use Filament\\Forms\\Components\\Select;
use Filament\\Forms\\Components\\TextInput;
use Filament\\Forms\\Components\\Toggle;
use Filament\\Resources\\Resource;
use Filament\\Schemas\\Components\\Section;
use Filament\\Schemas\\Schema;
use Filament\\Tables\\Columns\\IconColumn;
use Filament\\Tables\\Columns\\TextColumn;
use Filament\\Tables\\Filters\\SelectFilter;
use Filament\\Tables\\Table;

class PosCashDenominationResource extends Resource
{
    protected static ?string $model = PosCashDenomination::class;
    protected static string | \\BackedEnum | null $navigationIcon = 'heroicon-o-banknotes';
    protected static ?int $navigationSort = 8;

    public static function getNavigationGroup(): string | \\UnitEnum | null { return __('Punto de venta'); }
    public static function getNavigationLabel(): string { return __('Denominaciones de efectivo'); }
    public static function getModelLabel(): string { return __('denominación'); }
    public static function getPluralModelLabel(): string { return __('denominaciones de efectivo'); }

    public static function canViewAny(): bool { return auth()->user()?->hasAdminPermission('pos_cash_denominations.view') ?? false; }
    public static function canCreate(): bool { return auth()->user()?->hasAdminPermission('pos_cash_denominations.create') ?? false; }
    public static function canEdit($record): bool { return auth()->user()?->hasAdminPermission('pos_cash_denominations.update') ?? false; }
    public static function canDelete($record): bool { return auth()->user()?->hasAdminPermission('pos_cash_denominations.delete') ?? false; }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Configuración de denominaciones'))->columns(2)->schema([
                Select::make('currency')->label(__('Moneda'))->options(['CUP' => 'CUP', 'USD' => 'USD'])->required(),
                Select::make('type')->label(__('Tipo'))->options(['bills' => __('Billete'), 'coins' => __('Moneda')])->required(),
                TextInput::make('value')->label(__('Valor nominal'))->numeric()->step('0.01')->minValue(0.01)->required()
                    ->helperText(__('Introduce el valor en la moneda seleccionada. Ejemplos: 1000 CUP, 0.25 USD.')),
                TextInput::make('sort_order')->label(__('Orden'))->numeric()->integer()->default(0),
                Toggle::make('is_active')->label(__('Disponible para el arqueo'))->default(true)
                    ->helperText(__('Las denominaciones inactivas no aparecerán en los nuevos cierres.')),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('currency')->label(__('Moneda'))->badge()->sortable(),
            TextColumn::make('type')->label(__('Tipo'))->formatStateUsing(fn ($state) => $state === 'bills' ? __('Billete') : __('Moneda'))->sortable(),
            TextColumn::make('value')->label(__('Valor nominal'))->formatStateUsing(fn ($state, PosCashDenomination $record) => number_format((float) $state, 2).' '.$record->currency)->sortable(),
            IconColumn::make('is_active')->label(__('Activo en arqueo'))->boolean(),
            TextColumn::make('sort_order')->label(__('Orden'))->sortable(),
        ])->filters([
            SelectFilter::make('currency')->options(['CUP' => 'CUP', 'USD' => 'USD']),
            SelectFilter::make('type')->options(['bills' => __('Billetes'), 'coins' => __('Monedas')]),
            SelectFilter::make('is_active')->options([1 => __('Activas'), 0 => __('Inactivas')]),
        ])->defaultSort('sort_order')->recordActions([
            \\Filament\\Actions\\EditAction::make()->visible(fn (PosCashDenomination $record): bool => static::canEdit($record)),
            \\Filament\\Actions\\DeleteAction::make()->requiresConfirmation()->visible(fn (PosCashDenomination $record): bool => static::canDelete($record)),
        ])->headerActions([
            \\Filament\\Actions\\CreateAction::make()->label(__('Nueva denominación'))->visible(static::canCreate()),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPosCashDenominations::route('/'),
            'create' => CreatePosCashDenomination::route('/create'),
            'edit' => EditPosCashDenomination::route('/{record}/edit'),
        ];
    }
}
