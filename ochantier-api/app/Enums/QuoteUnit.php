<?php

namespace App\Enums;

/**
 * Unité d’une ligne de devis (items[].unit) : seule liste des unités proposées. La validation du brouillon, les
 * options de la proposition et les référentiels en dérivent. Le code est enregistré et imprimé tel quel sur le devis.
 */
enum QuoteUnit: string
{
    case Unite = 'u';
    case Metre = 'm';
    case MetreCarre = 'm²';
    case MetreLineaire = 'ml';
    case MetreCube = 'm³';
    case Heure = 'h';
    case Jour = 'jour';
    case Forfait = 'forfait';
    case Kilogramme = 'kg';
    case Litre = 'L';

    public function label(): string
    {
        return match ($this) {
            self::Unite => 'Unité',
            self::Metre => 'Mètre',
            self::MetreCarre => 'Mètre carré',
            self::MetreLineaire => 'Mètre linéaire',
            self::MetreCube => 'Mètre cube',
            self::Heure => 'Heure',
            self::Jour => 'Jour',
            self::Forfait => 'Forfait',
            self::Kilogramme => 'Kilogramme',
            self::Litre => 'Litre',
        };
    }

    /**
     * Symbole affiché à côté de la quantité : le code lui-même pour toutes les unités proposées.
     */
    public function symbol(): string
    {
        return $this->value;
    }

    /**
     * Codes acceptés, dans l’ordre d’affichage.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Unités proposées avec libellé et symbole, dans l’ordre d’affichage.
     *
     * @return list<array{code: string, label: string, symbol: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $unit) => ['code' => $unit->value, 'label' => $unit->label(), 'symbol' => $unit->symbol()], self::cases());
    }
}
