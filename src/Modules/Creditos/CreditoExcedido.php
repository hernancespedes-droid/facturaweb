<?php
declare(strict_types=1);

namespace App\Modules\Creditos;

/** Al grabar, con el cliente bloqueado, el crédito ya no entra en el límite (otra venta lo usó mientras tanto). */
final class CreditoExcedido extends \RuntimeException
{
}
