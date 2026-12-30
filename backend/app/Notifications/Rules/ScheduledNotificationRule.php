<?php

declare(strict_types=1);

namespace App\Notifications\Rules;

use Maya\Messaging\Publishers\NotificationPublisher;

interface ScheduledNotificationRule
{
    /**
     * Evalúa la regla con los parámetros configurados en el dashboard y publica
     * notificaciones según corresponda.
     *
     * Un fallo que afecte a la regla entera (consulta, configuración, ningún aviso enviado) se
     * lanza: el comando lo registra y no la da por ejecutada. El de un destinatario se registra
     * y se sigue.
     *
     * @param  array<string, mixed>  $params  Parámetros de la regla (umbral, días, ...)
     * @param  string  $severity  Severidad configurada para la regla
     * @param  RuleAudience  $audience  A quién puede llegar: fuera de ella no se avisa a nadie
     * @param  array<string, mixed>|null  $conditions  Payload del motor de condiciones (nullable; solo GenericConditionEvaluator lo usa)
     * @return int Número de notificaciones publicadas
     */
    public function evaluate(NotificationPublisher $publisher, array $params, string $severity, RuleAudience $audience, ?array $conditions = null): int;
}
