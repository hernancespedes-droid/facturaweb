<?php
declare(strict_types=1);

namespace App\Core;

/**
 * La API de Claude (Anthropic), común a todo lo que lee imágenes o PDF con IA: «Facturar desde una foto» (FacturacionMasiva\LectorFoto)
 * «Subir facturas de compra» (Compras\LectorFactura) y «Cargar stock desde una imagen» (Stock\LectorStock).
 *
 * Configuración, sección 'ia' (config/local.php del master o la config de la instalación del cliente):
 *   modo   apagado | simulado | produccion  (simulado: cada lector devuelve un ejemplo fijo, para pruebas sin internet)
 *   clave  clave de la API de Anthropic (console.anthropic.com), nunca al repositorio
 *   modelo modelo con visión (por omisión claude-sonnet-5-5)
 *
 * IA incluida (0.80.0, D-194…D-196): un cliente NO tiene la clave. Con el módulo «ia» prendido (Instalaciones → Módulos) y conectado con el master
 * (la sección 'soporte' que escribe el master), preguntar() le pide la IA al master por /api/v1/ia/preguntar con su clave de soporte. El master
 * controla el saldo de lecturas, llama a Anthropic con SU clave, anota tokens y costo (Ia\MedidorIa) y descuenta. Sin saldo: IaSinCredito.
 * En la principal (o un cliente con clave propia) se llama directo y igual se anota el consumo, sin tope.
 * Lectura = 1 por página de PDF o foto; el texto suelto, 1 cada 20.000 caracteres; mínimo 1 por pedido (lecturas()).
 *
 * Asistente (0.87.0, D-228…D-230): en la principal la clave, el modo y los modelos se cargan en Sistema → IA (storage/ia.php, cfg()), que gana sobre
 * config/local.php. Las instrucciones largas van con caché de Anthropic: lo que está antes de CORTE_CACHE (o todo, si no está) se cachea y lo de
 * después cambia en cada pedido. Cada $uso puede tener su modelo y esfuerzo (USOS): el asistente usa 'modelo_asistente' y esfuerzo bajo.
 */
final class Ia
{
    private const API = 'https://api.anthropic.com/v1/messages';

    /** @var null|callable(string $url, string[] $cabeceras, string $cuerpo): array{status:int,body:string} para pruebas */
    public static $transporte = null;

    /** Caracteres de texto que valen una lectura. */
    public const CARACTERES_LECTURA = 20000;
    /** Tope de páginas (fotos + páginas de PDF) por pedido y de tamaño del pedido. */
    public const MAX_PAGINAS = 20;
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** Para pruebas: el pedido al master. function (string $url, array $cabeceras, array $cuerpo): array{status:int,body:string} */
    public static $transporteMaster = null;

    /** Separa, en las instrucciones, lo fijo (se cachea en Anthropic y se lee a un 10 % del precio) de lo que cambia en cada pedido. */
    public const CORTE_CACHE = "\n<<<FW-FIN-FIJO>>>\n";
    /** Instrucciones desde este largo van con caché (por debajo Anthropic no cachea). */
    private const CACHE_DESDE = 4000;
    /** Ajustes por uso: modelo (clave de la config 'ia') y esfuerzo. */
    public const USOS = ['asistente' => ['modelo' => 'modelo_asistente', 'esfuerzo' => 'low']];

    /** Para pruebas: otro archivo en lugar de storage/ia.php. */
    public static ?string $archivo = null;

    /** Lo último que se gastó en esta instalación (lecturas y saldo que queda, si lo informó el master), para mostrarlo. @var array{lecturas:int,disponibles:?int}|null */
    public static ?array $ultimo = null;

    public static function archivo(): string
    {
        return self::$archivo ?? \App\App::storage('ia.php');
    }

    /**
     * Un dato de la sección 'ia'. En la principal (sin instancia) lo guardado en Sistema → IA (storage/ia.php) gana sobre config/local.php;
     * los clientes usan solo su config (la clave nunca la tienen: piden al master).
     */
    public static function cfg(string $clave, mixed $omision = null): mixed
    {
        if (!Modulos::esCliente() && is_file(self::archivo())) {
            $p = leer_php_fresco(self::archivo());
            if (is_array($p) && array_key_exists($clave, $p) && $p[$clave] !== '') {
                return $p[$clave];
            }
        }
        return Config::get('ia.' . $clave, $omision);
    }

    /** ¿Este pedido va al master? Cliente sin clave propia, con el módulo «ia» y conectado con el master. */
    public static function porMaster(): bool
    {
        return Modulos::esCliente() && trim((string) self::cfg('clave', '')) === '' && (string) self::cfg('modo', '') !== 'simulado'
            && Modulos::activo('ia') && (string) Config::get('soporte.url', '') !== '' && (string) Config::get('soporte.clave', '') !== '';
    }

    public static function modo(): string
    {
        if (self::porMaster()) {
            return 'produccion';
        }
        $m = (string) self::cfg('modo', 'apagado');
        if ($m === 'produccion' && trim((string) self::cfg('clave', '')) === '') {
            return 'apagado';
        }
        return in_array($m, ['simulado', 'produccion'], true) ? $m : 'apagado';
    }

    public static function disponible(): bool
    {
        return self::modo() !== 'apagado';
    }

    /**
     * Manda un mensaje (instrucciones + contenido: imágenes, documentos y texto) y devuelve el texto de la respuesta.
     * @param array<int,array<string,mixed>> $contenido bloques de la API (image, document, text)
     * @param null|callable $transporte el de quien llama (si tiene uno para pruebas); si no, Ia::$transporte o curl
     */
    public static function preguntar(string $instrucciones, array $contenido, int $maxTokens = 4000, ?callable $transporte = null, string $uso = ''): string
    {
        $lecturas = self::lecturas($contenido);
        if (self::porMaster()) {
            return self::alMaster($instrucciones, $contenido, $maxTokens, $uso, $lecturas);
        }
        $r = self::llamar($instrucciones, $contenido, $maxTokens, $transporte, $uso);
        // En la principal (o con clave propia) se anota igual, sin tope: así se ve cuánto gasta cada función.
        \App\Modules\Ia\MedidorIa::anotarLibre('', $lecturas, $uso, self::usuario(), $r['entrada'], $r['salida'], $r['modelo']);
        self::$ultimo = ['lecturas' => $lecturas, 'disponibles' => null];
        return $r['texto'];
    }

    /**
     * Llama a Anthropic con la clave de esta instalación y devuelve el texto y lo que consumió (lo usa el master para atender a los clientes).
     * @param array<int,array<string,mixed>> $contenido
     * @return array{texto:string,entrada:int,salida:int,modelo:string}
     */
    public static function llamar(string $instrucciones, array $contenido, int $maxTokens = 4000, ?callable $transporte = null, string $uso = ''): array
    {
        $ajuste = self::USOS[$uso] ?? [];
        $modelo = (string) self::cfg('modelo', 'claude-sonnet-5-5') ?: 'claude-sonnet-5-5';
        if (isset($ajuste['modelo']) && trim((string) self::cfg($ajuste['modelo'], '')) !== '') {
            $modelo = trim((string) self::cfg($ajuste['modelo']));
        }
        $pedido = [
            'model' => $modelo,
            'max_tokens' => $maxTokens,
            'system' => self::sistema($instrucciones),
            'messages' => [['role' => 'user', 'content' => $contenido]],
        ];
        if (isset($ajuste['esfuerzo'])) {
            $pedido['output_config'] = ['effort' => $ajuste['esfuerzo']];
        }
        $cuerpo = (string) json_encode($pedido, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cab = ['x-api-key: ' . trim((string) self::cfg('clave', '')), 'anthropic-version: 2023-06-01', 'content-type: application/json'];
        $t = $transporte ?? self::$transporte;
        $r = $t !== null ? $t(self::API, $cab, $cuerpo) : self::curl($cab, $cuerpo);
        $d = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $msg = is_array($d) ? (string) ($d['error']['message'] ?? '') : '';
            throw new \RuntimeException('La IA respondió ' . $r['status'] . ($msg !== '' ? ': ' . mb_substr($msg, 0, 160) : '') . '.');
        }
        if (($d['stop_reason'] ?? '') === 'refusal') {
            throw new \RuntimeException('La IA no quiso responder ese pedido.');
        }
        $texto = '';
        foreach ((array) ($d['content'] ?? []) as $c) {
            if (is_array($c) && ($c['type'] ?? '') === 'text') {
                $texto .= (string) $c['text'];
            }
        }
        $u = is_array($d['usage'] ?? null) ? $d['usage'] : [];
        // Tokens de entrada «equivalentes» para el costo: escribir la caché vale 1,25 y leerla 0,1 de un token común (así US$ del mes no se infla con la caché).
        $entrada = (int) ($u['input_tokens'] ?? 0) + (int) round(1.25 * (int) ($u['cache_creation_input_tokens'] ?? 0))
            + (int) round(0.1 * (int) ($u['cache_read_input_tokens'] ?? 0));
        return ['texto' => $texto, 'entrada' => $entrada, 'salida' => (int) ($u['output_tokens'] ?? 0), 'modelo' => (string) ($d['model'] ?? $modelo)];
    }

    /**
     * Las instrucciones como bloques de la API: si son largas, lo fijo (antes de CORTE_CACHE) va con cache_control y lo que cambia, aparte.
     * Cortas quedan como texto, igual que antes.
     * @return string|array<int,array<string,mixed>>
     */
    public static function sistema(string $instrucciones): string|array
    {
        $partes = explode(self::CORTE_CACHE, $instrucciones, 2);
        $fijo = $partes[0];
        $variable = trim($partes[1] ?? '');
        if (mb_strlen($fijo) < self::CACHE_DESDE) {
            return $variable === '' ? $fijo : $fijo . "\n\n" . $variable;
        }
        $bloques = [['type' => 'text', 'text' => $fijo, 'cache_control' => ['type' => 'ephemeral']]];
        if ($variable !== '') {
            $bloques[] = ['type' => 'text', 'text' => $variable];
        }
        return $bloques;
    }

    /**
     * Lecturas que vale un pedido (DECISIÓN D-195): 1 por foto, 1 por página de PDF, el texto 1 cada CARACTERES_LECTURA; mínimo 1.
     * Las instrucciones no cuentan (son del sistema, no del cliente).
     * @param array<int,array<string,mixed>> $contenido
     */
    public static function lecturas(array $contenido): int
    {
        $paginas = 0;
        $caracteres = 0;
        foreach ($contenido as $b) {
            $tipo = (string) ($b['type'] ?? '');
            if ($tipo === 'image') {
                $paginas++;
            } elseif ($tipo === 'document') {
                $src = (array) ($b['source'] ?? []);
                if (($src['media_type'] ?? '') === 'application/pdf') {
                    $paginas += self::paginasPdf((string) base64_decode((string) ($src['data'] ?? ''), true));
                } else {
                    $caracteres += mb_strlen((string) ($src['data'] ?? ''));
                }
            } elseif ($tipo === 'text') {
                $caracteres += mb_strlen((string) ($b['text'] ?? ''));
            }
        }
        // El texto corto que acompaña a una imagen («devolvé solo el JSON») no suma: se redondea hacia abajo si ya hay páginas.
        $deTexto = $paginas > 0 ? intdiv($caracteres, self::CARACTERES_LECTURA) : (int) ceil($caracteres / self::CARACTERES_LECTURA);
        return max(1, $paginas + $deTexto);
    }

    /** Páginas de un PDF (cuenta los objetos /Type /Page; si no encuentra ninguno, 1). */
    public static function paginasPdf(string $pdf): int
    {
        $n = preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $pdf);
        if (!$n) {
            // PDF con los objetos comprimidos: el /Count del árbol de páginas
            $n = preg_match_all('#/Count\s+(\d+)#', $pdf, $m) ? max(array_map('intval', $m[1])) : 0;
        }
        return max(1, (int) $n);
    }

    private static function usuario(): string
    {
        try {
            $u = \App\Modules\Auth\Auth::usuario();
            return is_array($u) ? (string) ($u['usuario'] ?? '') : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /** @param array<int,array<string,mixed>> $contenido */
    private static function alMaster(string $instrucciones, array $contenido, int $maxTokens, string $uso, int $lecturas): string
    {
        $pedido = (string) json_encode(['instrucciones' => $instrucciones, 'contenido' => $contenido, 'max_tokens' => $maxTokens, 'uso' => $uso,
            'usuario' => self::usuario()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($pedido) > self::MAX_BYTES * 1.4) {
            throw new \RuntimeException('Lo que se quiere leer es muy pesado (hasta ' . (self::MAX_BYTES >> 20) . ' MB por vez).');
        }
        $r = self::pedirAlMaster('/preguntar', ['pedido' => $pedido]);
        $d = json_decode($r['body'], true);
        $d = is_array($d) ? $d : [];
        if ($r['status'] === 402) {
            throw new IaSinCredito((string) ($d['error'] ?? 'No te quedan lecturas de IA.'));
        }
        if ($r['status'] < 200 || $r['status'] >= 300 || empty($d['ok'])) {
            throw new \RuntimeException((string) ($d['error'] ?? ('El servicio de IA de O&S no respondió (' . ($r['status'] ?: 'sin respuesta') . ').')));
        }
        self::$ultimo = ['lecturas' => (int) ($d['lecturas'] ?? $lecturas), 'disponibles' => isset($d['saldo']['disponibles']) ? (int) $d['saldo']['disponibles'] : null];
        return (string) ($d['texto'] ?? '');
    }

    /**
     * Saldo de lecturas de esta instalación (en un cliente se lo pregunta al master) y sus últimos consumos.
     * @return array<string,mixed>|null null si la IA no pasa por el master
     */
    public static function saldoDelMaster(): ?array
    {
        if (!self::porMaster()) {
            return null;
        }
        $r = self::pedirAlMaster('/saldo', []);
        $d = json_decode($r['body'], true);
        if ($r['status'] < 200 || $r['status'] >= 300 || !is_array($d) || empty($d['ok'])) {
            throw new \RuntimeException('No se pudo consultar el saldo de IA en O&S (' . ($r['status'] ?: 'sin respuesta') . ').');
        }
        return $d;
    }

    /** @param array<string,string> $cuerpo @return array{status:int,body:string} */
    private static function pedirAlMaster(string $ruta, array $cuerpo): array
    {
        $url = rtrim((string) Config::get('soporte.url'), '/') . '/api/v1/ia' . $ruta;
        $cab = ['X-FW-Instancia' => (string) Config::get('instancia.host', ''), 'X-FW-Clave' => (string) Config::get('soporte.clave', ''), 'Accept' => 'application/json'];
        if (self::$transporteMaster !== null) {
            return (self::$transporteMaster)($url, $cab, $cuerpo);
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Este servidor no tiene curl: no se puede usar la lectura con IA.');
        }
        $h = [];
        foreach ($cab as $k => $v) {
            $h[] = $k . ': ' . $v;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $h, CURLOPT_POSTFIELDS => http_build_query($cuerpo), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 150]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $body === false ? 0 : $status, 'body' => (string) $body];
    }

    /** El primer objeto JSON de la respuesta (tolera texto o ```json alrededor). @return array<string,mixed>|null */
    public static function json(string $texto): ?array
    {
        $i = strpos($texto, '{');
        $j = strrpos($texto, '}');
        $d = $i !== false && $j !== false && $j > $i ? json_decode(substr($texto, $i, $j - $i + 1), true) : null;
        return is_array($d) ? $d : null;
    }

    /** @param string[] $cabeceras @return array{status:int,body:string} */
    private static function curl(array $cabeceras, string $cuerpo): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Este servidor no tiene curl: no se puede usar la lectura con IA.');
        }
        $ch = curl_init(self::API);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => $cabeceras, CURLOPT_POSTFIELDS => $cuerpo, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('No se pudo conectar con el servicio de IA' . ($err !== '' ? ' (' . $err . ')' : '') . '.');
        }
        return ['status' => $status, 'body' => (string) $body];
    }
}
