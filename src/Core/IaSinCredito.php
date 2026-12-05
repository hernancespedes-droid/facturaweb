<?php
declare(strict_types=1);

namespace App\Core;

/**
 * La IA no se puede usar porque a esta instalación no le quedan lecturas (o pasó el tope del día, o el master no le dio IA).
 * El mensaje es para mostrar tal cual. Quien llama a Ia::preguntar puede atraparla aparte para ofrecer comprar más lecturas (0.80.0, D-194).
 */
final class IaSinCredito extends \RuntimeException
{
}
