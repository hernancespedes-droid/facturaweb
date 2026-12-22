<?php
declare(strict_types=1);

// Servidor SMTP de mentira que acepta muchas conexiones, una atrás de otra (envíos a varios clientes): php smtp_varios.php <puerto> <carpeta>
// Cada mensaje aceptado queda en <carpeta>/<NNN>-<destinatario>.eml. A «rechazado…@» le contesta 550. Con <carpeta>/caido, la casilla no deja entrar (535).
[, $puerto, $dir] = $argv;
$srv = stream_socket_server('tcp://127.0.0.1:' . $puerto, $errno, $errstr);
if ($srv === false) {
    fwrite(STDERR, "$errstr\n");
    exit(1);
}
echo "LISTO\n";
$n = 0;
while (($c = @stream_socket_accept($srv, 120)) !== false) {
    clearstatcache();
    $estado = '';
    $msg = '';
    $para = '';
    fwrite($c, "220 fake\r\n");
    while (($l = fgets($c)) !== false) {
        if ($estado === 'datos') {
            if ($l === ".\r\n") {
                $f = sprintf('%s/%03d-%s.eml', $dir, ++$n, $para);
                file_put_contents($f . '.tmp', $msg);
                rename($f . '.tmp', $f);
                $estado = '';
                fwrite($c, "250 recibido\r\n");
            } else {
                $msg .= str_starts_with($l, '..') ? substr($l, 1) : $l;
            }
            continue;
        }
        if ($estado === 'usuario' || $estado === 'clave') {
            fwrite($c, $estado === 'usuario' ? "334 UGFzc3dvcmQ6\r\n" : (is_file($dir . '/caido') ? "535 no\r\n" : "235 ok\r\n"));
            $estado = $estado === 'usuario' ? 'clave' : '';
            continue;
        }
        $u = strtoupper(trim($l));
        if ($u === 'AUTH LOGIN') {
            $estado = 'usuario';
            fwrite($c, "334 VXNlcm5hbWU6\r\n");
        } elseif (str_starts_with($u, 'RCPT TO:')) {
            $para = strtolower(trim(substr(trim($l), 8), '<> '));
            fwrite($c, str_starts_with($para, 'rechazado') ? "550 no existe\r\n" : "250 ok\r\n");
        } elseif ($u === 'DATA') {
            $estado = 'datos';
            $msg = '';
            fwrite($c, "354 siga\r\n");
        } elseif ($u === 'QUIT') {
            fwrite($c, "221 chau\r\n");
            break;
        } else {
            fwrite($c, "250 ok\r\n");
        }
    }
    fclose($c);
}
