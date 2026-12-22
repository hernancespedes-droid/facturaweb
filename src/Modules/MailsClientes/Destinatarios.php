<?php
declare(strict_types=1);

namespace App\Modules\MailsClientes;

use App\Core\Db;

/**
 * A quién va un mail (0.89.0, D-244): los clientes activos, todos o solo los que tienen una factura vigente en el período. Se usa el mail para las facturas de la ficha
 * y, si no tiene, el de resúmenes. Cada dirección recibe un solo mail aunque esté en varios clientes; las dadas de baja no van.
 */
final class Destinatarios
{
    /**
     * @param array<string,mixed> $e el envío (destino, desde, hasta, con_presupuestos)
     * @return array{clientes:array<int,array{codigo:int,nombre:string,mails:string[],ultima:?string}>,sin_mail:array<int,array{codigo:int,nombre:string}>,bajas:array<int,array{codigo:int,nombre:string,mail:string}>}
     */
    public static function buscar(array $e): array
    {
        $pdo = Db::pdo();
        $tipos = (int) $e['con_presupuestos'] === 1 ? "'FC', 'PR'" : "'FC'";
        if ($e['destino'] === 'T') {
            $st = $pdo->query('SELECT c.codigo, c.razon_social, c.emailfc, c.emaillis, NULL AS ultima FROM clientes c WHERE c.activo = 1 ORDER BY c.razon_social, c.codigo');
        } else {
            $st = $pdo->prepare("SELECT c.codigo, c.razon_social, c.emailfc, c.emaillis, f.ultima FROM clientes c
                JOIN (SELECT cliente, MAX(fecha) AS ultima FROM subdiario WHERE tipo IN ({$tipos}) AND estado = '' AND fecha BETWEEN ? AND ? GROUP BY cliente) f ON f.cliente = c.codigo
                WHERE c.activo = 1 ORDER BY c.razon_social, c.codigo");
            $st->execute([$e['desde'], $e['hasta']]);
        }
        $bajas = array_fill_keys(array_map('mb_strtolower', $pdo->query('SELECT mail FROM mails_bajas')->fetchAll(\PDO::FETCH_COLUMN)), true);
        $out = ['clientes' => [], 'sin_mail' => [], 'bajas' => []];
        foreach ($st->fetchAll() as $c) {
            $codigo = (int) $c['codigo'];
            $nombre = trim((string) $c['razon_social']);
            $mails = self::mails((string) $c['emailfc']) ?: self::mails((string) $c['emaillis']);
            if ($mails === []) {
                $out['sin_mail'][] = ['codigo' => $codigo, 'nombre' => $nombre];
                continue;
            }
            $van = array_values(array_filter($mails, static fn (string $m): bool => !isset($bajas[$m])));
            if ($van === []) {
                $out['bajas'][] = ['codigo' => $codigo, 'nombre' => $nombre, 'mail' => implode('; ', $mails)];
                continue;
            }
            $out['clientes'][] = ['codigo' => $codigo, 'nombre' => $nombre, 'mails' => $van, 'ultima' => $c['ultima'] !== null ? (string) $c['ultima'] : null];
        }
        return $out;
    }

    /** Los mails válidos de un campo de la ficha, en minúscula y sin repetir (los datos migrados pueden traer cualquier cosa). @return string[] */
    public static function mails(string $campo): array
    {
        $out = [];
        foreach (preg_split('/[;,\s]+/', mb_strtolower($campo)) ?: [] as $m) {
            if ($m !== '' && filter_var($m, FILTER_VALIDATE_EMAIL) !== false) {
                $out[$m] = $m;
            }
        }
        return array_values($out);
    }

    /**
     * Una fila por dirección, sin los clientes destildados.
     * @param array<int,array{codigo:int,nombre:string,mails:string[]}> $clientes @param int[] $excluidos @return array<string,array{cliente:int,nombre:string}> mail => cliente
     */
    public static function direcciones(array $clientes, array $excluidos): array
    {
        $fuera = array_fill_keys($excluidos, true);
        $out = [];
        foreach ($clientes as $c) {
            if (isset($fuera[$c['codigo']])) {
                continue;
            }
            foreach ($c['mails'] as $m) {
                $out[$m] ??= ['cliente' => $c['codigo'], 'nombre' => $c['nombre']];
            }
        }
        return $out;
    }
}
