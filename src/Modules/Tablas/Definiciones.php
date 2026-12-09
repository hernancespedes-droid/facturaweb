<?php
declare(strict_types=1);

namespace App\Modules\Tablas;

/**
 * Las 12 tablas del menú Tablas del VFP (menu1, opciones TA a TM), en el orden del VFP. Cada una se administra con
 * la misma pantalla genérica (TablasController); acá se declara qué campos tiene, cuáles forman la clave O&S
 * (no se cambian después del alta, porque los usan los maestros), qué se ve en la grilla y quién la usa
 * (para no borrar un código que todavía usa un cliente o un artículo).
 *
 * Tipos de campo: texto, entero, decimal, fecha, si_no, opciones (lista fija), ref (código de otra tabla),
 * cuit, email.
 */
final class Definiciones
{
    /** @return array<string,array<string,mixed>> */
    public static function todas(): array
    {
        $cod = static fn (int $largo, string $tipo = 'texto') => ['label' => 'Código', 'tipo' => $tipo, 'largo' => $largo, 'requerido' => true, 'clave' => true];
        $desc = static fn (int $largo = 30) => ['label' => 'Descripción', 'tipo' => 'texto', 'largo' => $largo, 'requerido' => true];
        $pct = static fn (string $label) => ['label' => $label, 'tipo' => 'decimal', 'dec' => 2, 'min' => 0, 'max' => 999.99];
        $margen = static fn (string $lista, ?string $grupo = null) => ['label' => 'Margen ' . $lista . ' (% sobre el costo)', 'tipo' => 'decimal', 'dec' => 2, 'min' => 0,
            'max' => 99999, 'nulo' => true] + ($grupo !== null ? ['grupo' => $grupo] : []);
        return [
            'sucursales' => [
                'titulo' => 'Sucursales', 'singular' => 'sucursal', 'vfp' => 'TA',
                'ayuda' => 'Puntos de venta y la numeración de cada comprobante (último número usado).',
                'campos' => [
                    'codigo' => $cod(5, 'entero') + ['max' => 99],
                    'descripcion' => $desc(),
                    'direccion' => ['label' => 'Dirección', 'tipo' => 'texto', 'largo' => 60],
                    'prefijo' => ['label' => 'Punto de venta', 'tipo' => 'entero', 'min' => 0, 'max' => 99998, 'requerido' => true],
                    'ultima_factura_a' => ['label' => 'Última factura A', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_factura_b' => ['label' => 'Última factura B', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_factura_c' => ['label' => 'Última factura C', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_factura_e' => ['label' => 'Última factura E', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_nc_a' => ['label' => 'Última nota de crédito A', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_nc_b' => ['label' => 'Última nota de crédito B', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_nc_c' => ['label' => 'Última nota de crédito C', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_nd_a' => ['label' => 'Última nota de débito A', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_nd_b' => ['label' => 'Última nota de débito B', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultima_nd_c' => ['label' => 'Última nota de débito C', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultimo_recibo' => ['label' => 'Último recibo', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'ultimo_remito' => ['label' => 'Último remito', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeración'],
                    'iva_1' => $pct('IVA 1 (%)') + ['grupo' => 'Facturación'],
                    'iva_2' => $pct('IVA 2 (%)') + ['grupo' => 'Facturación'],
                    'copias_fac' => ['label' => 'Copias de cada factura', 'tipo' => 'entero', 'min' => 1, 'max' => 9, 'grupo' => 'Facturación'],
                    'fac_electronica' => ['label' => 'Factura electrónica', 'tipo' => 'si_no', 'grupo' => 'Facturación'],
                    'emailenvio' => ['label' => 'Mail desde el que se envían las facturas', 'tipo' => 'email', 'largo' => 100, 'grupo' => 'Facturación'],
                ],
                'lista' => ['codigo', 'descripcion', 'prefijo', 'ultima_factura_a', 'ultima_factura_b'],
                'orden' => 'codigo',
            ],
            'rubros' => [
                'titulo' => 'Rubros', 'singular' => 'rubro', 'vfp' => 'TB',
                'campos' => [
                    'codigo' => $cod(3), 'descripcion' => $desc(),
                    // D-130: margen de ganancia sobre el costo de cada lista; vacío = toma el general de Parámetros (los % del VFP quedan en la base, sin uso)
                    'margen_l1' => $margen('lista 1'), 'margen_l2' => $margen('lista 2'), 'margen_l3' => $margen('lista 3'), 'margen_oferta' => $margen('oferta'),
                ],
                'lista' => ['codigo', 'descripcion', 'margen_l1', 'margen_l2', 'margen_l3', 'margen_oferta'],
                'orden' => 'codigo',
                'usos' => [['articulos', ['rubro' => 'codigo'], 'artículos'], ['subrubros', ['rubro' => 'codigo'], 'subrubros']],
            ],
            'subrubros' => [
                'titulo' => 'Subrubros', 'singular' => 'subrubro', 'vfp' => 'TC',
                'campos' => [
                    'rubro' => ['label' => 'Rubro', 'tipo' => 'ref', 'ref' => 'rubros', 'requerido' => true, 'clave' => true],
                    'codigo' => $cod(3), 'descripcion' => $desc(),
                    'porcentaje_subrubro_l1' => $pct('% lista 1'), 'porcentaje_subrubro_l2' => $pct('% lista 2'), 'porcentaje_subrubro_l3' => $pct('% lista 3'),
                ],
                'lista' => ['rubro', 'codigo', 'descripcion'],
                'orden' => 'rubro, codigo',
                'usos' => [['articulos', ['rubro' => 'rubro', 'subrubro' => 'codigo'], 'artículos']],
            ],
            'provincias' => [
                'titulo' => 'Provincias', 'singular' => 'provincia', 'vfp' => 'TD',
                'campos' => ['codigo' => $cod(2), 'descripcion' => $desc()],
                'lista' => ['codigo', 'descripcion'],
                'orden' => 'descripcion',
                'usos' => [['clientes', ['provincia' => 'codigo'], 'clientes'], ['transportes', ['provincia' => 'codigo'], 'transportes']],
            ],
            'parametros' => [
                'titulo' => 'Parámetros', 'singular' => 'parámetros', 'vfp' => 'TE', 'unico' => true,
                'ayuda' => 'Datos de la empresa que factura (van impresos en los comprobantes) y numeradores generales.',
                'campos' => [
                    'empresa' => ['label' => 'Razón social', 'tipo' => 'texto', 'largo' => 120, 'requerido' => true],
                    'cuit' => ['label' => 'CUIT', 'tipo' => 'cuit'],
                    'iva' => ['label' => 'Condición de IVA', 'tipo' => 'opciones', 'opciones' => self::CONDICIONES_EMPRESA],
                    'tk_iva' => ['label' => 'Condición de IVA (texto impreso)', 'tipo' => 'texto', 'largo' => 40],
                    'tk_i_brutos' => ['label' => 'Ingresos brutos', 'tipo' => 'texto', 'largo' => 20],
                    'inicio_actividades' => ['label' => 'Inicio de actividades', 'tipo' => 'fecha'],
                    'tk_direccion' => ['label' => 'Domicilio comercial', 'tipo' => 'texto', 'largo' => 100],
                    'tk_telefono' => ['label' => 'Teléfono', 'tipo' => 'texto', 'largo' => 40],
                    'mail' => ['label' => 'Mail', 'tipo' => 'email', 'largo' => 100],
                    'ultimo_cliente' => ['label' => 'Último código de cliente', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeradores'],
                    'ultimo_recibo' => ['label' => 'Último recibo', 'tipo' => 'entero', 'min' => 0, 'max' => 99999999, 'grupo' => 'Numeradores'],
                    'por_impuesto' => $pct('% impuesto') + ['grupo' => 'Numeradores'],
                    'caja_tope' => ['label' => 'Tope de caja por movimiento manual ($; 0 = sin tope)', 'tipo' => 'decimal', 'dec' => 2, 'min' => 0, 'max' => 999999999999, 'grupo' => 'Mostrador', 'modulo' => 'caja'],
                    'impresion' => ['label' => 'Impresión de comprobantes (hoja A4 o ticket de impresora térmica; el PDF y los envíos siguen igual)', 'tipo' => 'opciones', 'opciones' => self::PAPELES, 'grupo' => 'Mostrador'],
                    'kiosco' => ['label' => 'Habilitar modo Kiosco (carrito de mostrador con los productos en tarjetas; al finalizar genera un presupuesto)', 'tipo' => 'si_no', 'grupo' => 'Mostrador', 'modulo' => 'kiosco'],
                    'ticket_cambio' => ['label' => 'Habilita modo ticket de cambio (ticket sin importes para regalos y cambio de mercadería)', 'tipo' => 'si_no', 'grupo' => 'Mostrador', 'modulo' => 'cambios'],
                    'margen_l1' => $margen('lista 1', 'Precios') + ['ayuda' => 'General: vale para los rubros y artículos que no tienen el suyo. Vacío = esa lista no se calcula sola.'],
                    'margen_l2' => $margen('lista 2', 'Precios'),
                    'margen_l3' => $margen('lista 3', 'Precios'),
                    'margen_oferta' => $margen('oferta', 'Precios'),
                    'precio_redondeo' => ['label' => 'Redondeo del precio calculado (hacia arriba)', 'tipo' => 'opciones', 'opciones' => self::REDONDEOS, 'grupo' => 'Precios'],
                    'precios_con_iva' => ['label' => 'Los precios de venta incluyen IVA (precio final). Solo cambia algo si la empresa es responsable inscripta.', 'tipo' => 'si_no', 'grupo' => 'Precios'],
                ],
                'lista' => ['empresa', 'cuit'],
                'orden' => 'id',
            ],
            'bancos' => [
                'titulo' => 'Bancos', 'singular' => 'banco', 'vfp' => 'TF',
                'campos' => ['codigo' => $cod(5, 'entero') + ['max' => 999], 'descripcion' => $desc()],
                'lista' => ['codigo', 'descripcion'],
                'orden' => 'codigo',
            ],
            'retenciones' => [
                'titulo' => 'Retenciones', 'singular' => 'retención', 'vfp' => '',
                'campos' => [
                    'codigo' => $cod(5, 'entero') + ['max' => 999], 'descripcion' => $desc(40),
                    'impuesto' => ['label' => 'Impuesto', 'tipo' => 'opciones', 'requerido' => true, 'opciones' => self::IMPUESTOS_RETENCION],
                    'provincia' => ['label' => 'Provincia (Ingresos Brutos)', 'tipo' => 'ref', 'ref' => 'provincias'],
                ],
                'lista' => ['codigo', 'descripcion', 'impuesto', 'provincia'],
                'orden' => 'codigo',
                'ayuda' => 'Las retenciones que te practican los clientes al pagar. Una por cada impuesto y jurisdicción (por ejemplo, Ingresos Brutos de cada provincia). Se eligen al cargar un recibo.',
                'usos' => [['cobra_retenciones', ['retencion' => 'codigo'], 'recibos']],
            ],
            'cotizacion_dolar' => [
                'titulo' => 'Cotizaciones del dólar', 'singular' => 'cotización', 'vfp' => 'TG',
                'campos' => [
                    'fecha' => ['label' => 'Fecha', 'tipo' => 'fecha', 'requerido' => true, 'clave' => true],
                    'importe' => ['label' => 'Importe ($ por dólar)', 'tipo' => 'decimal', 'dec' => 4, 'min' => 0.0001, 'max' => 99999999, 'requerido' => true],
                    'observaciones' => ['label' => 'Observaciones', 'tipo' => 'texto', 'largo' => 50],
                ],
                'lista' => ['fecha', 'importe', 'observaciones'],
                'orden' => 'fecha DESC',
            ],
            'vendedores' => [
                'titulo' => 'Vendedores', 'singular' => 'vendedor', 'vfp' => 'TI',
                'campos' => ['codigo' => $cod(2), 'descripcion' => $desc(), 'comision_1' => $pct('Comisión 1 (%)'), 'comision_2' => $pct('Comisión 2 (%)')],
                'lista' => ['codigo', 'descripcion', 'comision_1', 'comision_2'],
                'orden' => 'codigo',
                'usos' => [['clientes', ['vendedor' => 'codigo'], 'clientes']],
            ],
            'tasas_iva' => [
                'titulo' => 'Alícuotas de IVA', 'singular' => 'alícuota', 'vfp' => 'TJ',
                'campos' => ['codigo' => $cod(2), 'descripcion' => $desc(), 'porcentaje' => $pct('Porcentaje') + ['requerido' => true]],
                'lista' => ['codigo', 'descripcion', 'porcentaje'],
                'orden' => 'porcentaje DESC',
                'usos' => [['articulos', ['alicuota' => 'codigo'], 'artículos']],
            ],
            'condicionpago' => [
                'titulo' => 'Condiciones de pago', 'singular' => 'condición de pago', 'vfp' => 'TK',
                'campos' => ['codigo' => $cod(2), 'descripcion' => $desc()],
                'lista' => ['codigo', 'descripcion'],
                'orden' => 'codigo',
                'usos' => [['clientes', ['condicionpago' => 'codigo'], 'clientes']],
            ],
            'transportes' => [
                'titulo' => 'Transportes', 'singular' => 'transporte', 'vfp' => 'TL',
                'campos' => [
                    'codigo' => $cod(5, 'entero') + ['max' => 999], 'descripcion' => $desc(),
                    'domicilio' => ['label' => 'Domicilio', 'tipo' => 'texto', 'largo' => 60],
                    'localidad' => ['label' => 'Localidad', 'tipo' => 'texto', 'largo' => 40],
                    'codigo_postal' => ['label' => 'Código postal', 'tipo' => 'texto', 'largo' => 8],
                    'provincia' => ['label' => 'Provincia', 'tipo' => 'ref', 'ref' => 'provincias'],
                    'telefono' => ['label' => 'Teléfono', 'tipo' => 'texto', 'largo' => 60],
                    'cuit' => ['label' => 'CUIT', 'tipo' => 'cuit'],
                ],
                'lista' => ['codigo', 'descripcion', 'localidad', 'telefono'],
                'orden' => 'codigo',
                'usos' => [['clientes', ['transporte' => 'codigo'], 'clientes']],
            ],
            'forma_de_pagos' => [
                'titulo' => 'Formas de pago', 'singular' => 'forma de pago', 'vfp' => 'TM',
                'campos' => [
                    'codigo' => $cod(2), 'descripcion' => $desc(),
                    'tipo' => ['label' => 'Tipo de pago', 'tipo' => 'opciones', 'requerido' => true, 'opciones' => self::TIPOS_PAGO],
                    'recargo' => $pct('Recargo (%)'),
                    'acepta_vuelto' => ['label' => 'Acepta vuelto (si el cliente paga de más se le devuelve)', 'tipo' => 'si_no'],
                    'cta_contable' => ['label' => 'Imputación (cuenta contable)', 'tipo' => 'entero', 'min' => 0, 'max' => 9999],
                ],
                'lista' => ['codigo', 'descripcion', 'tipo', 'acepta_vuelto', 'recargo'],
                'orden' => 'codigo',
            ],
        ];
    }

    /** Tipo de forma de pago (combo de forma_de_pagos.scx). */
    public const TIPOS_PAGO = [1 => 'Efectivo', 2 => 'Tickets', 3 => 'Tarjeta', 4 => 'Dólares', 5 => 'Cheques', 6 => 'Cta./Cte.', 7 => 'Ajuste', 8 => 'Nota de crédito', 9 => 'Gastos', 10 => 'Billetera virtual'];

    public const IMPUESTOS_RETENCION = [1 => 'Ganancias', 2 => 'IVA', 3 => 'Ingresos Brutos', 4 => 'SUSS', 9 => 'Otra'];

    /** Condición de IVA del emisor (mismos códigos que el cliente). */
    public const PAPELES = ['a4' => 'Hoja A4', 't80' => 'Ticket 80 mm (impresora térmica)', 't50' => 'Ticket 50 mm (impresora térmica)'];
    /** Redondeo hacia arriba del precio calculado desde el costo (parametros.precio_redondeo). */
    public const REDONDEOS = ['0' => 'Sin redondeo (centavos)', '1' => 'A $ 1', '10' => 'A $ 10', '50' => 'A $ 50', '100' => 'A $ 100'];

    public const CONDICIONES_EMPRESA = [1 => 'Responsable Inscripto', 7 => 'Monotributo', 4 => 'Exento'];

    /** @return array<string,mixed>|null */
    public static function de(string $tabla): ?array
    {
        $d = self::todas()[$tabla] ?? null;
        if ($d === null) {
            return null;
        }
        // DECISIÓN D-213: un campo con 'modulo' es una opción que el master le da al cliente (Administrar → Módulos). Con el módulo apagado no se muestra ni
        // se graba; prendido, aparece en la pantalla (p. ej. Parámetros → «Habilitar modo Kiosco») y el cliente decide si la marca.
        $d['campos'] = array_filter($d['campos'], static fn (array $c) => !isset($c['modulo']) || \App\Core\Modulos::activo((string) $c['modulo']));
        return $d + ['tabla' => $tabla, 'permiso' => 'tablas.' . $tabla, 'usos' => [], 'unico' => false, 'ayuda' => ''];
    }

    /** Campos que forman la clave O&S. @return string[] */
    public static function clave(array $def): array
    {
        return array_keys(array_filter($def['campos'], static fn ($c) => !empty($c['clave'])));
    }
}
