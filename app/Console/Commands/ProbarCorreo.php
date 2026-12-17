<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Envía un correo de prueba en el momento (sin cola) con la configuración MAIL_*
 * del .env, para verificar el SMTP en local o en el servidor.
 */
class ProbarCorreo extends Command
{
    protected $signature = 'correo:probar {destino : Correo al que se envía la prueba}';

    protected $description = 'Envía un correo de prueba con la configuración SMTP actual';

    public function handle(): int
    {
        $destino = $this->argument('destino');

        $this->line('Mailer: '.config('mail.default'));
        $this->line('Servidor: '.config('mail.mailers.smtp.host').':'.config('mail.mailers.smtp.port').' ('.(config('mail.mailers.smtp.scheme') ?: 'sin esquema').')');
        $this->line('Remitente: '.config('mail.from.address').' <'.config('mail.from.name').'>');

        try {
            Mail::raw(
                "Correo de prueba de SERVIOPS.\n\nSi lo recibió, el envío de notificaciones por correo está funcionando.\n\nEnviado: ".now()->format('d/m/Y H:i:s'),
                fn ($m) => $m->to($destino)->subject('SERVIOPS — correo de prueba')
            );
        } catch (\Throwable $e) {
            $this->error('No se pudo enviar: '.$e->getMessage());

            return self::FAILURE;
        }

        if (config('mail.default') === 'log') {
            $this->warn('MAIL_MAILER=log: el correo NO salió, quedó escrito en storage/logs/laravel.log.');
        } else {
            $this->info("Enviado a {$destino}. Revise la bandeja de entrada (y la de spam).");
        }

        return self::SUCCESS;
    }
}
