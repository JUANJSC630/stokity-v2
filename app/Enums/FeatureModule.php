<?php

namespace App\Enums;

/**
 * Optional catalog modules the super admin switches on per tenant
 * (tenants.features). Unlike BusinessSetting::MODULE_DEFAULTS — which a
 * tenant admin toggles and which fail open — these fail closed: a module or
 * option absent from tenants.features is off, for every existing and new
 * tenant. No business type restricts them: any tenant may enable any module.
 *
 * Options are stored as "<module>.<option>" keys and only count while their
 * module is on. A module ships to the panel only once it is listed in
 * config('feature_modules.released'), and each option once it is listed in
 * config('feature_modules.released_options'), so a half-built module or
 * option can never be switched on in production.
 */
enum FeatureModule: string
{
    case Batches = 'batches';
    case DrugInfo = 'drug_info';
    case Presentations = 'presentations';
    case ControlledDrugs = 'controlled_drugs';
    case ColdChain = 'cold_chain';
    case ElectronicInvoicing = 'einvoicing';
    case Commissions = 'commissions';

    public function label(): string
    {
        return match ($this) {
            self::Batches => 'Lotes y vencimientos',
            self::DrugInfo => 'Ficha del medicamento',
            self::Presentations => 'Presentaciones y venta por unidades',
            self::ControlledDrugs => 'Control especial y fórmula médica',
            self::ColdChain => 'Cadena de frío',
            self::ElectronicInvoicing => 'Facturación electrónica',
            self::Commissions => 'Comisiones por vendedor',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Batches => 'Lote y fecha de vencimiento por ingreso de mercancía; el stock sigue siendo la suma de sus lotes.',
            self::DrugInfo => 'Principio activo, concentración, forma farmacéutica, laboratorio y registro sanitario en el producto.',
            self::Presentations => 'Cajas y blísteres que se convierten a unidades al recibir mercancía y como atajos en el POS.',
            self::ControlledDrugs => 'Avisa en el POS qué productos requieren fórmula médica. Los de control especial piden cliente identificado y número de fórmula, y quedan en un registro consultable.',
            self::ColdChain => 'Marca los productos que requieren refrigeración y, opcionalmente, un registro de temperatura.',
            self::ElectronicInvoicing => 'Factura electrónica de la DIAN (vía Factus) para las ventas y notas crédito para devoluciones y anulaciones.',
            self::Commissions => 'Porcentaje de comisión por producto (solo productos sin IVA), calculado al vender para los vendedores marcados, y un reporte por quincena.',
        };
    }

    /**
     * Sub-options switched on separately inside the module.
     *
     * @return array<string, string> option => label
     */
    public function options(): array
    {
        return match ($this) {
            self::Batches => [
                'expiry_alerts' => 'Semáforo de vencimientos y listado de vencidos',
                'fefo' => 'Vender primero el lote que vence primero (FEFO)',
                'block_expired' => 'Bloquear la venta de lotes vencidos',
                'traceability' => 'Trazabilidad: de qué lote salió cada venta',
                'write_off' => 'Baja por vencimiento o daño, con motivo y destino',
            ],
            self::ColdChain => [
                'temperature_log' => 'Registro de temperatura',
            ],
            default => [],
        };
    }

    public function isReleased(): bool
    {
        return in_array($this->value, config('feature_modules.released', []), true);
    }

    public function isOptionReleased(string $option): bool
    {
        return in_array("{$this->value}.{$option}", config('feature_modules.released_options', []), true);
    }

    /** @return list<self> */
    public static function released(): array
    {
        return array_values(array_filter(self::cases(), fn (self $module) => $module->isReleased()));
    }

    /**
     * Every storable key of the released modules: "batches", "batches.fefo"...
     *
     * @return list<string>
     */
    public static function releasedKeys(): array
    {
        $keys = [];

        foreach (self::released() as $module) {
            $keys[] = $module->value;

            foreach (array_keys($module->options()) as $option) {
                if ($module->isOptionReleased($option)) {
                    $keys[] = "{$module->value}.{$option}";
                }
            }
        }

        return $keys;
    }

    /**
     * Whether a key belongs to this catalog (released or not), as opposed
     * to a BusinessSetting::MODULE_DEFAULTS key.
     */
    public static function owns(string $key): bool
    {
        return self::tryFrom(explode('.', $key, 2)[0]) !== null;
    }
}
