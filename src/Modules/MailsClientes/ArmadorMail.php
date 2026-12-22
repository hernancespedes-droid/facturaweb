<?php
declare(strict_types=1);

namespace App\Modules\MailsClientes;

/** El mail tal como llega (0.89.0): versión con diseño (tabla y estilos en línea, lo que entienden Gmail y Outlook) y versión de solo texto. */
final class ArmadorMail
{
    /** Lo que el usuario puede escribir para que salga el nombre de cada cliente. */
    public const NOMBRE = '{cliente}';
    public const CID = 'imagen@facturaweb';

    /** Asunto final. @param array<string,mixed> $e el envío */
    public static function asunto(array $e, string $nombre): string
    {
        $a = str_replace(self::NOMBRE, $nombre, (string) $e['asunto']);
        return (int) $e['publicidad'] === 1 ? 'Publicidad: ' . $a : $a;
    }

    /** @param array<string,mixed> $e */
    public static function texto(array $e, string $nombre, string $empresa, string $urlBaja): string
    {
        $t = str_replace(["\r\n", "\r"], "\n", str_replace(self::NOMBRE, $nombre, (string) $e['texto']));
        return str_replace("\n", "\r\n", trim($t) . "\n\n--\n" . self::pie($empresa) . "\nPara no recibir más estos mails: " . $urlBaja . "\n");
    }

    /**
     * @param array<string,mixed> $e
     * @param string $imagen origen de la imagen ('cid:…' en el mail, 'data:…' en la vista previa) o '' si no lleva
     */
    public static function html(array $e, string $nombre, string $empresa, string $urlBaja, string $imagen): string
    {
        $img = $imagen === '' ? '' : '<tr><td style="padding:0"><img src="' . e($imagen) . '" width="600" alt="' . e((string) $e['asunto'])
            . '" style="display:block;width:100%;max-width:600px;height:auto;border:0"></td></tr>';
        $txt = trim((string) $e['texto']) === '' ? '' : '<tr><td style="padding:24px 28px;font:16px/1.55 Arial,Helvetica,sans-serif;color:#1d2433">'
            . self::parrafos(str_replace(self::NOMBRE, $nombre, trim((string) $e['texto']))) . '</td></tr>';
        return '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e(self::asunto($e, $nombre)) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f1f3f7"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f1f3f7"><tr><td align="center" style="padding:20px 10px">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff">'
            . ((int) $e['imagen_abajo'] === 1 ? $txt . $img : $img . $txt)
            . '</table><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px"><tr>'
            . '<td align="center" style="padding:16px 20px;font:12px/1.5 Arial,Helvetica,sans-serif;color:#5b6475">' . e(self::pie($empresa))
            . '<br><a href="' . e($urlBaja) . '" style="color:#5b6475;text-decoration:underline">No quiero recibir más estos mails</a></td></tr></table></td></tr></table></body></html>';
    }

    private static function pie(string $empresa): string
    {
        return 'Recibís este mail porque sos cliente' . ($empresa !== '' ? ' de ' . $empresa : '') . '. Podés pedir en cualquier momento que no te escribamos más (Ley 25.326, art. 27).';
    }

    /** Texto plano → HTML: escapado, con los enlaces y los mails tocables y los renglones respetados. */
    public static function parrafos(string $t): string
    {
        $out = '';
        // se parte por los enlaces y cada pedazo se escapa por separado: nada de lo escrito llega como HTML
        foreach (preg_split('~(https?://[^\s<>"]+[^\s<>".,;:!?)])~i', str_replace(["\r\n", "\r"], "\n", $t), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $p) {
            $out .= $i % 2 === 1 ? '<a href="' . e($p) . '" style="color:#1a56db">' . e($p) . '</a>' : nl2br(e($p), false);
        }
        return $out;
    }
}
