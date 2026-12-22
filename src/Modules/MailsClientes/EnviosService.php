<?php
declare(strict_types=1);

namespace App\Modules\MailsClientes;

use App\Core\Db;
use App\Core\Mailer;
use App\Core\Modulos;
use App\Core\Valida;
use App\Modules\Articulos\Foto;
use App\Modules\Auth\Auth;
use App\Modules\Compartir\CompartirService;
use App\Modules\Compras\ComprasService;
use App\Modules\Configuracion\Configuracion;
use PDO;

/**
 * Mails a clientes (0.89.0, D-243…D-248): borrador (texto, imagen del cuerpo, adjuntos y a quién) → se revisa → «Enviar» deja una fila por dirección en la cola
 * → procesar() los va mandando de a pocos, uno por dirección, sin pasar el tope por hora. Un solo proceso manda a la vez por instalación (GET_LOCK).
 */
final class EnviosService
{
    public const ESTADOS = ['B' => 'Borrador', 'E' => 'Enviando', 'P' => 'En pausa', 'T' => 'Terminado', 'X' => 'Cancelado'];
    public const ESTADOS_DESTINO = ['P' => 'Pendiente', 'V' => 'Saliendo', 'E' => 'Enviado', 'F' => 'No salió', 'B' => 'Se dio de baja'];
    public const MAX_ADJUNTOS = 5;
    public const MAX_BYTES_ADJUNTOS = 5 * 1024 * 1024;
    /** La imagen se ve a 600 px de ancho; al doble queda nítida en el celular. */
    public const IMAGEN_ANCHO = 1200;
    public const IMAGEN_ALTO = 4000;
    /** Mails que fallan seguidos antes de frenar todo (suele ser la casilla o un tope del hosting, no los clientes). */
    public const FALLAS_PARA_PAUSAR = 5;
    public const POR_VEZ = 5;
    public const SEGUNDOS_POR_VEZ = 8;

    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Db::pdo();
    }

    // ---------------------------------------------------------------- borrador

    /**
     * Crea el borrador ($id null) o lo modifica.
     * @param array<string,mixed> $post @param array<string,mixed> $files
     * @return array{id:?int,errores:array<string,string>}
     */
    public function guardar(?int $id, array $post, array $files, int $usuarioId): array
    {
        $viejo = $id !== null ? $this->obtener($id) : null;
        if ($id !== null && ($viejo === null || $viejo['estado'] !== 'B')) {
            return ['id' => null, 'errores' => ['general' => 'Ese mail ya se envió: no se puede cambiar. Usá «Usar de nuevo» para armar otro igual.']];
        }
        $err = [];
        $d = [
            'asunto' => trim((string) preg_replace('/\s+/u', ' ', (string) ($post['asunto'] ?? ''))),
            'texto' => trim(str_replace("\r\n", "\n", (string) ($post['texto'] ?? ''))),
            'imagen_abajo' => ($post['imagen_abajo'] ?? '') === '1' ? 1 : 0,
            'publicidad' => ($post['publicidad'] ?? '') === '1' ? 1 : 0,
            'destino' => ($post['destino'] ?? '') === 'T' ? 'T' : 'F',
            'desde' => null, 'hasta' => null,
            'con_presupuestos' => ($post['con_presupuestos'] ?? '') === '1' ? 1 : 0,
            'responder_a' => mb_strtolower(trim((string) ($post['responder_a'] ?? ''))),
        ];
        if ($d['asunto'] === '' || mb_strlen($d['asunto']) > 150) {
            $err['asunto'] = $d['asunto'] === '' ? 'Escribí el asunto.' : 'Hasta 150 letras.';
        }
        if (mb_strlen($d['texto']) > 10000) {
            $err['texto'] = 'El texto es demasiado largo (hasta 10.000 letras).';
        }
        if ($d['responder_a'] !== '' && (filter_var($d['responder_a'], FILTER_VALIDATE_EMAIL) === false || strlen($d['responder_a']) > 150)) {
            $err['responder_a'] = 'No es un mail válido.';
        }
        if ($d['destino'] === 'F') {
            $d['desde'] = Valida::fecha((string) ($post['desde'] ?? ''));
            $d['hasta'] = Valida::fecha((string) ($post['hasta'] ?? ''));
            if ($d['desde'] === null || $d['hasta'] === null) {
                $err['desde'] = 'Completá desde y hasta qué fecha (dd/mm/aaaa).';
            } elseif ($d['desde'] > $d['hasta']) {
                $err['desde'] = 'La fecha «desde» es posterior a «hasta».';
            }
        }

        $quitar = array_map('intval', (array) ($post['quitar'] ?? []));
        $imagen = null;
        $subida = ComprasService::archivosSubidos($files['imagen'] ?? null)[0] ?? null;
        if ($subida !== null && (int) ($subida['error'] ?? 0) !== UPLOAD_ERR_NO_FILE) {
            $r = (int) $subida['error'] !== UPLOAD_ERR_OK || !is_file((string) $subida['tmp_name'])
                ? ['error' => 'No se pudo recibir la imagen: puede pesar más de lo que acepta el servidor (' . ini_get('upload_max_filesize') . ').']
                : Foto::comoJpeg((string) $subida['tmp_name'], self::IMAGEN_ANCHO, self::IMAGEN_ALTO);
            if (isset($r['error'])) {
                $err['imagen'] = $r['error'];
            } else {
                $imagen = (string) $r['jpeg'];
            }
        }
        $quedan = array_filter($viejo['archivos'] ?? [], static fn (array $a): bool => !in_array((int) $a['id'], $quitar, true));
        $adjuntos = [];
        foreach (ComprasService::archivosSubidos($files['adjuntos'] ?? null) as $f) {
            if ((int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $a = self::leerAdjunto($f);
            if (isset($a['error'])) {
                $err['adjuntos'] = $a['error'];
                break;
            }
            $adjuntos[] = $a;
        }
        $adjQuedan = array_filter($quedan, static fn (array $a): bool => $a['clase'] === 'A');
        if (count($adjQuedan) + count($adjuntos) > self::MAX_ADJUNTOS) {
            $err['adjuntos'] ??= 'Hasta ' . self::MAX_ADJUNTOS . ' archivos adjuntos.';
        }
        if (array_sum(array_column($adjQuedan, 'bytes')) + array_sum(array_map(static fn (array $a): int => strlen($a['contenido']), $adjuntos)) > self::MAX_BYTES_ADJUNTOS) {
            $err['adjuntos'] ??= 'Los adjuntos juntos pueden pesar hasta 5 MB (se mandan a cada cliente). Si es un catálogo grande, poné un enlace en el texto.';
        }
        $tieneImagen = $imagen !== null || array_filter($quedan, static fn (array $a): bool => $a['clase'] === 'I') !== [];
        if ($d['texto'] === '' && !$tieneImagen) {
            $err['texto'] ??= 'Escribí el texto o elegí una imagen.';
        }
        if ($err !== []) {
            return ['id' => null, 'errores' => $err];
        }

        $this->pdo->beginTransaction();
        try {
            if ($id === null) {
                $cols = array_keys($d);
                $this->pdo->prepare('INSERT INTO envios_mail (' . implode(', ', $cols) . ', usuario_id, creado_en) VALUES (' . str_repeat('?, ', count($cols)) . '?, NOW())')
                    ->execute([...array_values($d), $usuarioId ?: null]);
                $id = (int) $this->pdo->lastInsertId();
            } else {
                $st = $this->pdo->prepare('SELECT estado FROM envios_mail WHERE id = ? FOR UPDATE');
                $st->execute([$id]);
                if ($st->fetchColumn() !== 'B') {
                    $this->pdo->rollBack();
                    return ['id' => null, 'errores' => ['general' => 'Ese mail se acaba de enviar desde otra pantalla: no se puede cambiar.']];
                }
                $this->pdo->prepare('UPDATE envios_mail SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($d))) . ' WHERE id = ?')
                    ->execute([...array_values($d), $id]);
                $borrar = $this->pdo->prepare('DELETE FROM envios_mail_archivos WHERE envio_id = ? AND id = ?');
                foreach ($quitar as $a) {
                    $borrar->execute([$id, $a]);
                }
            }
            if ($imagen !== null) {
                $this->pdo->prepare("DELETE FROM envios_mail_archivos WHERE envio_id = ? AND clase = 'I'")->execute([$id]);
                $this->archivar($id, 'I', 'imagen.jpg', 'image/jpeg', $imagen);
            }
            foreach ($adjuntos as $a) {
                $this->archivar($id, 'A', $a['nombre'], Mailer::tipo($a['nombre']), $a['contenido']);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['id' => $id, 'errores' => []];
    }

    private function archivar(int $id, string $clase, string $nombre, string $mime, string $bin): void
    {
        $st = $this->pdo->prepare('INSERT INTO envios_mail_archivos (envio_id, clase, nombre, mime, bytes, contenido) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ([$id, $clase, $nombre, $mime, strlen($bin)] as $i => $v) {
            $st->bindValue($i + 1, $v);
        }
        $st->bindValue(6, $bin, PDO::PARAM_LOB);
        $st->execute();
    }

    /** Un adjunto subido, controlado por su contenido (la extensión tiene que coincidir). @param array<string,mixed> $f @return array{nombre?:string,contenido?:string,error?:string} */
    private static function leerAdjunto(array $f): array
    {
        $original = basename((string) ($f['name'] ?? 'adjunto'));
        if ((int) $f['error'] !== UPLOAD_ERR_OK || !is_file((string) $f['tmp_name'])) {
            return ['error' => '«' . $original . '»: no se pudo recibir. Puede pesar más de lo que acepta el servidor (' . ini_get('upload_max_filesize') . ').'];
        }
        if ((int) filesize((string) $f['tmp_name']) > self::MAX_BYTES_ADJUNTOS) {
            return ['error' => 'Los adjuntos juntos pueden pesar hasta 5 MB (se mandan a cada cliente). Si es un catálogo grande, poné un enlace en el texto.'];
        }
        $bin = (string) file_get_contents((string) $f['tmp_name']);
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $ok = match ($ext) {
            'pdf' => ComprasService::mimeDe($bin) === 'application/pdf',
            'jpg', 'jpeg' => ComprasService::mimeDe($bin) === 'image/jpeg',
            'png' => ComprasService::mimeDe($bin) === 'image/png',
            'webp' => ComprasService::mimeDe($bin) === 'image/webp',
            'xlsx', 'docx' => str_starts_with($bin, "PK\x03\x04"),
            'xls', 'doc' => str_starts_with($bin, "\xD0\xCF\x11\xE0"),
            default => false,
        };
        if (!$ok) {
            return ['error' => '«' . $original . '»: los adjuntos pueden ser PDF, Word, Excel o imágenes (JPG, PNG, WEBP).'];
        }
        $base = trim(preg_replace('/[^\p{L}\p{N}_.\- ()]+/u', '_', pathinfo($original, PATHINFO_FILENAME)) ?? '');
        return ['nombre' => mb_substr($base !== '' ? $base : 'adjunto', 0, 120) . '.' . $ext, 'contenido' => $bin];
    }

    /** Otro borrador con el mismo texto, imagen, adjuntos y filtro. */
    public function copiar(int $id, int $usuarioId): ?int
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('INSERT INTO envios_mail (asunto, texto, imagen_abajo, publicidad, destino, desde, hasta, con_presupuestos, responder_a, usuario_id, creado_en)
                SELECT asunto, texto, imagen_abajo, publicidad, destino, desde, hasta, con_presupuestos, responder_a, ?, NOW() FROM envios_mail WHERE id = ?');
            $st->execute([$usuarioId ?: null, $id]);
            $nuevo = $st->rowCount() === 1 ? (int) $this->pdo->lastInsertId() : null;
            if ($nuevo !== null) {
                $this->pdo->prepare('INSERT INTO envios_mail_archivos (envio_id, clase, nombre, mime, bytes, contenido)
                    SELECT ?, clase, nombre, mime, bytes, contenido FROM envios_mail_archivos WHERE envio_id = ? ORDER BY id')->execute([$nuevo, $id]);
            }
            $this->pdo->commit();
            return $nuevo;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function eliminarBorrador(int $id): bool
    {
        $st = $this->pdo->prepare("DELETE FROM envios_mail WHERE id = ? AND estado = 'B'");
        $st->execute([$id]);
        if ($st->rowCount() !== 1) {
            return false;
        }
        $this->pdo->prepare('DELETE FROM envios_mail_archivos WHERE envio_id = ?')->execute([$id]);
        return true;
    }

    // ---------------------------------------------------------------- consultar

    /** @return array<string,mixed>|null el envío con sus archivos (sin el contenido) y los códigos excluidos */
    public function obtener(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT e.*, u.nombre AS usuario FROM envios_mail e LEFT JOIN usuarios u ON u.id = e.usuario_id WHERE e.id = ?');
        $st->execute([$id]);
        $e = $st->fetch();
        if (!$e) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT id, clase, nombre, mime, bytes FROM envios_mail_archivos WHERE envio_id = ? ORDER BY id');
        $st->execute([$id]);
        $e['archivos'] = $st->fetchAll();
        $e['excluidos'] = array_map('intval', (array) json_decode((string) $e['excluidos'], true));
        return $e;
    }

    /** @return array<int,array<string,mixed>> todos los envíos, del más nuevo al más viejo, con cuántos salieron */
    public function listar(): array
    {
        return $this->pdo->query("SELECT e.id, e.asunto, e.destino, e.desde, e.hasta, e.estado, e.creado_en, e.lanzado_en, u.nombre AS usuario,
                COUNT(d.id) AS total, COALESCE(SUM(d.estado = 'E'), 0) AS enviados, COALESCE(SUM(d.estado = 'F'), 0) AS fallados
            FROM envios_mail e LEFT JOIN usuarios u ON u.id = e.usuario_id LEFT JOIN envios_mail_destinos d ON d.envio_id = e.id
            GROUP BY e.id, u.nombre ORDER BY e.id DESC LIMIT 300")->fetchAll();
    }

    /** @return array<int,array<string,mixed>> */
    public function destinos(int $id): array
    {
        $st = $this->pdo->prepare('SELECT id, cliente, nombre, mail, estado, error, enviado_en FROM envios_mail_destinos WHERE envio_id = ? ORDER BY nombre, id');
        $st->execute([$id]);
        return $st->fetchAll();
    }

    /** @return array{nombre:string,mime:string,contenido:string}|null */
    public function archivo(int $envio, int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT nombre, mime, contenido FROM envios_mail_archivos WHERE envio_id = ? AND id = ?');
        $st->execute([$envio, $id]);
        return $st->fetch() ?: null;
    }

    /** @return array{imagen:?string,adjuntos:array<string,string>} con el contenido, para mandar */
    private function contenidos(int $id): array
    {
        $st = $this->pdo->prepare('SELECT clase, nombre, contenido FROM envios_mail_archivos WHERE envio_id = ? ORDER BY id');
        $st->execute([$id]);
        $out = ['imagen' => null, 'adjuntos' => []];
        foreach ($st->fetchAll() as $a) {
            if ($a['clase'] === 'I') {
                $out['imagen'] = (string) $a['contenido'];
                continue;
            }
            $n = (string) $a['nombre'];
            for ($i = 2; isset($out['adjuntos'][$n]); $i++) { // dos archivos con el mismo nombre
                $n = pathinfo((string) $a['nombre'], PATHINFO_FILENAME) . " ({$i})." . pathinfo((string) $a['nombre'], PATHINFO_EXTENSION);
            }
            $out['adjuntos'][$n] = (string) $a['contenido'];
        }
        return $out;
    }

    /** El HTML del mail para la vista previa (la imagen va adentro, como datos). @param array<string,mixed> $e */
    public function vistaPrevia(array $e, string $nombre): string
    {
        $img = $this->contenidos((int) $e['id'])['imagen'];
        return ArmadorMail::html($e, $nombre, CompartirService::empresa(), '#', $img !== null ? 'data:image/jpeg;base64,' . base64_encode($img) : '');
    }

    // ---------------------------------------------------------------- mandar

    /** Guarda qué clientes se destildaron (solo en borrador). */
    public function excluir(int $id, string $json): void
    {
        $cods = array_values(array_unique(array_filter(array_map('intval', array_filter((array) json_decode($json, true), 'is_scalar')))));
        $this->pdo->prepare("UPDATE envios_mail SET excluidos = ? WHERE id = ? AND estado = 'B'")->execute([json_encode($cods), $id]);
    }

    /** Manda un mail de prueba, igual al que van a recibir. null si salió; si no, el motivo. */
    public function probar(int $id, string $mail): ?string
    {
        $e = $this->obtener($id);
        if ($e === null) {
            return 'Ese mail no existe.';
        }
        if (filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
            return 'Escribí a qué mail mandar la prueba.';
        }
        return $this->mandar($e, $this->contenidos($id), $mail, 'Nombre del Cliente', url_absoluta(url('/mails/baja/prueba')), null);
    }

    /**
     * Deja el envío en la cola. $esperados = cuántos mails vio el usuario al confirmar: si cambió (una factura nueva, una baja), no sale y se lo vuelve a mostrar.
     * @return array{ok:bool,mensaje:string}
     */
    public function lanzar(int $id, int $esperados): array
    {
        if (!Mailer::configurado()) {
            return ['ok' => false, 'mensaje' => 'El envío de mails no está configurado: pedile a O&S que cargue la casilla de salida.'];
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM envios_mail WHERE id = ? FOR UPDATE')->execute([$id]);
            $e = $this->obtener($id);
            $falla = null;
            $dirs = [];
            if ($e === null || $e['estado'] !== 'B') {
                $falla = 'Ese mail ya se envió.';
            } else {
                $dirs = Destinatarios::direcciones(Destinatarios::buscar($e)['clientes'], $e['excluidos']);
                if ($dirs === []) {
                    $falla = 'No quedó nadie para enviarle: elegí al menos un cliente con mail.';
                } elseif (count($dirs) !== $esperados) {
                    $falla = 'La lista cambió mientras la mirabas (ahora son ' . count($dirs) . ' mails). Revisala y volvé a confirmar.';
                }
            }
            if ($falla !== null) {
                $this->pdo->rollBack();
                return ['ok' => false, 'mensaje' => $falla];
            }
            $ins = $this->pdo->prepare('INSERT IGNORE INTO envios_mail_destinos (envio_id, cliente, nombre, mail, token) VALUES (?, ?, ?, ?, ?)');
            foreach ($dirs as $mail => $c) {
                $ins->execute([$id, $c['cliente'], $c['nombre'], (string) $mail, bin2hex(random_bytes(16))]);
            }
            $this->pdo->prepare("UPDATE envios_mail SET estado = 'E', motivo = '', lanzado_en = NOW(), base_url = ? WHERE id = ?")->execute([rtrim(url_absoluta(url('/')), '/'), $id]);
            $this->pdo->commit();
        } catch (\Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
        return ['ok' => true, 'mensaje' => 'Empezó el envío a ' . count($dirs) . (count($dirs) === 1 ? ' mail.' : ' mails.')];
    }

    /** pausar | seguir | cancelar | reintentar (los que no salieron). */
    public function accion(int $id, string $accion): bool
    {
        $pasar = function (string $de, string $a, string $extra = '') use ($id): bool {
            $st = $this->pdo->prepare("UPDATE envios_mail SET estado = ?, motivo = '', fallas_seguidas = 0{$extra} WHERE id = ? AND estado IN ({$de})");
            $st->execute([$a, $id]);
            return $st->rowCount() === 1;
        };
        if ($accion === 'reintentar') {
            if (!$pasar("'T', 'P'", 'E', ', terminado_en = NULL')) {
                return false;
            }
            $this->pdo->prepare("UPDATE envios_mail_destinos SET estado = 'P', error = '' WHERE envio_id = ? AND estado = 'F'")->execute([$id]);
            return true;
        }
        return match ($accion) {
            'pausar' => $pasar("'E'", 'P'),
            'seguir' => $pasar("'P'", 'E'),
            'cancelar' => $pasar("'E', 'P'", 'X', ', terminado_en = NOW()'),
            default => false,
        };
    }

    public static function porHora(): int
    {
        return max(1, Configuracion::entero('mails_clientes.por_hora', 100));
    }

    /**
     * Manda los que se pueda en unos segundos y dice cómo va. Si otro ya está mandando, no hace nada. @return array<string,mixed> ver progreso()
     */
    public function procesar(int $id, int $max = self::POR_VEZ, float $segundos = self::SEGUNDOS_POR_VEZ): array
    {
        $candado = 'fw_mails:' . md5((string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $st = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute([$candado]);
        if ((int) $st->fetchColumn() !== 1) {
            return ['espera' => 10] + $this->progreso($id);
        }
        try {
            // Con el candado en la mano nadie más está mandando: lo que quedó «saliendo» es de un pedido que se cortó y no se sabe si llegó. No se repite solo.
            $this->pdo->exec("UPDATE envios_mail_destinos SET estado = 'F', error = 'Se cortó mientras salía: puede haber llegado.' WHERE estado = 'V'");
            return $this->tanda($id, $max, microtime(true) + $segundos);
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$candado]);
        }
    }

    /** @return array<string,mixed> */
    private function tanda(int $id, int $max, float $fin): array
    {
        $e = $this->obtener($id);
        if ($e === null || $e['estado'] !== 'E') {
            return $this->progreso($id);
        }
        $cont = null;
        for ($i = 0; $i < $max && ($i === 0 || microtime(true) < $fin); $i++) {
            $st = $this->pdo->prepare('SELECT estado FROM envios_mail WHERE id = ?'); // pausa o cancelación desde otra pantalla
            $st->execute([$id]);
            if ($st->fetchColumn() !== 'E') {
                break;
            }
            $st = $this->pdo->prepare("SELECT d.*, b.mail AS baja FROM envios_mail_destinos d LEFT JOIN mails_bajas b ON b.mail = d.mail WHERE d.envio_id = ? AND d.estado = 'P' ORDER BY d.id LIMIT 1");
            $st->execute([$id]);
            $d = $st->fetch();
            if (!$d) {
                $this->pdo->prepare("UPDATE envios_mail SET estado = 'T', terminado_en = NOW() WHERE id = ? AND estado = 'E'")->execute([$id]);
                break;
            }
            if ($d['baja'] !== null) {
                $this->marcar((int) $d['id'], 'B');
                continue;
            }
            $enHora = (int) $this->pdo->query('SELECT COUNT(*) FROM envios_mail_destinos WHERE enviado_en > NOW() - INTERVAL 1 HOUR')->fetchColumn();
            if ($enHora >= self::porHora()) {
                return ['espera' => 60, 'tope' => true] + $this->progreso($id);
            }
            $cont ??= $this->contenidos($id);
            $this->marcar((int) $d['id'], 'V');
            $error = $this->mandar($e, $cont, (string) $d['mail'], (string) $d['nombre'], $e['base_url'] . '/mails/baja/' . $d['token'], $e['base_url'] . '/api/v1/mails/baja/' . $d['token']);
            if ($error === null) {
                $this->pdo->prepare("UPDATE envios_mail_destinos SET estado = 'E', error = '', enviado_en = NOW() WHERE id = ?")->execute([$d['id']]);
                $this->pdo->prepare('UPDATE envios_mail SET fallas_seguidas = 0 WHERE id = ?')->execute([$id]);
                continue;
            }
            if (Mailer::$falla === Mailer::FALLA_SERVIDOR) { // la casilla no anda: este mail no salió y los demás tampoco van a salir
                $this->marcar((int) $d['id'], 'P');
                $this->pausar($id, $error);
                break;
            }
            $this->marcar((int) $d['id'], 'F', $error);
            $this->pdo->prepare('UPDATE envios_mail SET fallas_seguidas = fallas_seguidas + 1 WHERE id = ?')->execute([$id]);
            $st = $this->pdo->prepare('SELECT fallas_seguidas FROM envios_mail WHERE id = ?');
            $st->execute([$id]);
            if ((int) $st->fetchColumn() >= self::FALLAS_PARA_PAUSAR) {
                $this->pausar($id, 'Fallaron ' . self::FALLAS_PARA_PAUSAR . ' mails seguidos. El último: ' . $error);
                break;
            }
        }
        return $this->progreso($id);
    }

    private function marcar(int $destino, string $estado, string $error = ''): void
    {
        $this->pdo->prepare('UPDATE envios_mail_destinos SET estado = ?, error = ? WHERE id = ?')->execute([$estado, mb_substr($error, 0, 500), $destino]);
    }

    private function pausar(int $id, string $motivo): void
    {
        $this->pdo->prepare("UPDATE envios_mail SET estado = 'P', motivo = ?, fallas_seguidas = 0 WHERE id = ? AND estado = 'E'")->execute([mb_substr($motivo, 0, 500), $id]);
    }

    /** @return array{id:int,estado:string,total:int,enviados:int,fallados:int,bajas:int,pendientes:int,motivo:string} */
    public function progreso(int $id): array
    {
        $st = $this->pdo->prepare("SELECT e.estado, e.motivo, COUNT(d.id) AS total, COALESCE(SUM(d.estado = 'E'), 0) AS enviados, COALESCE(SUM(d.estado = 'F'), 0) AS fallados,
            COALESCE(SUM(d.estado = 'B'), 0) AS bajas, COALESCE(SUM(d.estado IN ('P', 'V')), 0) AS pendientes
            FROM envios_mail e LEFT JOIN envios_mail_destinos d ON d.envio_id = e.id WHERE e.id = ? GROUP BY e.id");
        $st->execute([$id]);
        $p = $st->fetch() ?: ['estado' => 'X', 'motivo' => '', 'total' => 0, 'enviados' => 0, 'fallados' => 0, 'bajas' => 0, 'pendientes' => 0];
        return ['id' => $id, 'estado' => (string) $p['estado'], 'motivo' => (string) $p['motivo']]
            + array_map('intval', array_intersect_key($p, array_flip(['total', 'enviados', 'fallados', 'bajas', 'pendientes'])));
    }

    /** @param array<string,mixed> $e @param array{imagen:?string,adjuntos:array<string,string>} $cont */
    private function mandar(array $e, array $cont, string $mail, string $nombre, string $urlBaja, ?string $urlUnClic): ?string
    {
        $empresa = CompartirService::empresa();
        $extra = ['html' => ArmadorMail::html($e, $nombre, $empresa, $urlBaja, $cont['imagen'] !== null ? 'cid:' . ArmadorMail::CID : '')];
        if ($cont['imagen'] !== null) {
            $extra['inline'] = [ArmadorMail::CID => ['nombre' => 'imagen.jpg', 'mime' => 'image/jpeg', 'contenido' => $cont['imagen']]];
        }
        if ($urlUnClic !== null) { // el botón «Cancelar suscripción» de Gmail y Outlook
            $extra['cabeceras'] = ['List-Unsubscribe' => '<' . $urlUnClic . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
        }
        return Mailer::enviar([$mail], ArmadorMail::asunto($e, $nombre), ArmadorMail::texto($e, $nombre, $empresa, $urlBaja), $cont['adjuntos'], null,
            (string) $e['responder_a'] !== '' ? (string) $e['responder_a'] : null, $extra);
    }

    /** El envío en curso que la pantalla de este usuario tiene que seguir empujando, o null (la mira el layout en cada pantalla). */
    public static function enviandoPara(): ?int
    {
        if (!Modulos::activo('mails_clientes') || !Auth::puede('clientes.mails')) {
            return null;
        }
        try {
            $id = Db::pdo()->query("SELECT id FROM envios_mail WHERE estado = 'E' ORDER BY id LIMIT 1")->fetchColumn();
            return $id !== false ? (int) $id : null;
        } catch (\PDOException) {
            return null; // antes de aplicar la migración
        }
    }

    // ---------------------------------------------------------------- bajas

    /** @return array<int,array<string,mixed>> */
    public function bajas(): array
    {
        return $this->pdo->query('SELECT b.*, c.razon_social FROM mails_bajas b LEFT JOIN clientes c ON c.codigo = b.cliente ORDER BY b.creado_en DESC, b.mail')->fetchAll();
    }

    public function cargarBaja(string $mail, int $usuarioId): bool
    {
        $mail = mb_strtolower(trim($mail));
        if (filter_var($mail, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $this->pdo->prepare("INSERT IGNORE INTO mails_bajas (mail, origen, usuario_id, creado_en) VALUES (?, 'M', ?, NOW())")->execute([$mail, $usuarioId ?: null]);
        return true;
    }

    public function quitarBaja(string $mail): void
    {
        $this->pdo->prepare('DELETE FROM mails_bajas WHERE mail = ?')->execute([$mail]);
    }

    /** @return array<string,mixed>|null a quién se le mandó el mail de ese enlace (y si ya está de baja) */
    public function porToken(string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT d.mail, d.cliente, d.envio_id, b.mail IS NOT NULL AS de_baja FROM envios_mail_destinos d LEFT JOIN mails_bajas b ON b.mail = d.mail WHERE d.token = ?');
        $st->execute([$token]);
        return $st->fetch() ?: null;
    }

    public function darDeBaja(string $token): ?string
    {
        $d = $this->porToken($token);
        if ($d === null) {
            return null;
        }
        $this->pdo->prepare("INSERT IGNORE INTO mails_bajas (mail, origen, cliente, envio_id, creado_en) VALUES (?, 'L', ?, ?, NOW())")->execute([$d['mail'], $d['cliente'], $d['envio_id']]);
        return (string) $d['mail'];
    }
}
