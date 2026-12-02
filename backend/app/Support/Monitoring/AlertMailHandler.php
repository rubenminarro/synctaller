<?php

namespace App\Support\Monitoring;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Canal de log `alerts` (C3, historial 2.120; reglas 6.38): cada línea de nivel error o más grave manda un correo a
 * `monitoring.alerts.mail_to`, con la frecuencia que permite AlertThrottle.
 *
 * El correo sale en el momento, sin la cola: la cola está en la base central y un aviso encolado no saldría justo
 * cuando la base falla. Si el envío falla, queda un aviso (warning) en el log, que no dispara otro correo; mientras se
 * manda uno, ningún error lleva a otro envío.
 */
final class AlertMailHandler extends AbstractProcessingHandler
{
    private static bool $sending = false;

    public function __construct(private readonly AlertThrottle $throttle, int|string|Level $level = Level::Error)
    {
        parent::__construct($level, true);
    }

    protected function write(LogRecord $record): void
    {
        $to = config('monitoring.alerts.mail_to', []);

        if (self::$sending || $to === []) {
            return;
        }

        self::$sending = true;

        try {
            $exception = ($record->context['exception'] ?? null) instanceof Throwable ? $record->context['exception'] : null;
            $occurrences = $this->throttle->hit(self::fingerprint($record, $exception), now()->getTimestamp());

            if ($occurrences === null) {
                return;
            }

            Mail::mailer(config('monitoring.alerts.mailer'))->raw(
                AlertMessage::body($record, $exception, $occurrences),
                fn (Message $message) => $message->to($to)->subject(AlertMessage::subject($record)),
            );
        } catch (Throwable $e) {
            Log::warning('No se pudo enviar la alerta por correo.', ['error' => $e->getMessage()]);
        } finally {
            self::$sending = false;
        }
    }

    /**
     * El mismo error: mismo mensaje y, si hay excepción, misma clase, archivo y línea.
     */
    private static function fingerprint(LogRecord $record, ?Throwable $exception): string
    {
        return sha1($record->message.'|'.($exception ? $exception::class.'|'.$exception->getFile().':'.$exception->getLine() : ''));
    }
}
