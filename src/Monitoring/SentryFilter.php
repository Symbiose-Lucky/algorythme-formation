<?php

declare(strict_types=1);

namespace App\Monitoring;

use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * Filtre appliqué avant chaque envoi d'événement à Sentry (option `before_send`).
 * Renvoyer null annule l'envoi.
 *
 * Version : v5
 */
final class SentryFilter
{
    public static function beforeSend(Event $event, ?EventHint $hint = null): ?Event
    {
        $exception = $hint?->exception;

        while ($exception instanceof \Throwable) {
            // Erreurs HTTP 4xx (404, 403, 405, 422…) : réponses normales, pas des bugs.
            if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
                return null;
            }

            // Commande console inexistante : erreur d'exploitation, pas un bug de l'application.
            if ($exception instanceof CommandNotFoundException) {
                return null;
            }

            // Fichier du cache absent pendant un déploiement (cache en cours de régénération),
            // qu'il s'agisse d'un warning (ErrorException) ou d'une erreur fatale (Error).
            $message = $exception->getMessage();
            if (str_contains($message, '/var/cache/')
                && (str_contains($message, 'Failed to open stream') || str_contains($message, 'Failed opening required'))
            ) {
                return null;
            }

            // Fichier de session du dossier système illisible : créé par un autre site du serveur,
            // sans conséquence (PHP ouvre une nouvelle session). Ne concerne que la lecture dans
            // /var/lib/php/sessions : une écriture impossible ou un dossier dédié cassé remontent toujours.
            if ($exception instanceof \ErrorException
                && str_contains($message, 'SessionHandler::read()')
                && str_contains($message, '/var/lib/php/sessions/')
                && str_contains($message, 'Permission denied')
            ) {
                return null;
            }

            // Dépréciations PHP : à traiter lors des montées de version, pas en alerte de prod.
            if ($exception instanceof \ErrorException
                && in_array($exception->getSeverity(), [E_DEPRECATED, E_USER_DEPRECATED], true)
            ) {
                return null;
            }

            // Requêtes de scanners avec trop de paramètres ou trop d'imbrication
            // (max_input_vars / max_input_nesting_level) : PHP tronque, l'application n'y est pour rien.
            if ($exception instanceof \ErrorException
                && str_contains($message, 'parse_str()')
                && str_contains($message, 'exceeded')
            ) {
                return null;
            }

            // Coupure MySQL passagère vue par le worker Messenger, relancé chaque minute.
            // Une panne durable de la base reste détectée par UptimeRobot (/health fait un SELECT 1).
            // instanceof ne plante pas si Messenger n'est pas installé.
            if ($exception instanceof TransportException
                && str_contains($message, 'MySQL server has gone away')
            ) {
                return null;
            }

            $exception = $exception->getPrevious();
        }

        return $event;
    }
}
