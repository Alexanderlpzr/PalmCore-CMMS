<?php

namespace App\Listeners;

use App\Domain\Notifications\InboxNotification;
use App\Domain\Notifications\NotificationKind;
use App\Domain\Notifications\Recipients;
use App\Domain\Platform\Services\BackupService;
use App\Filament\Platform\Pages\BackupsPage;
use App\Jobs\WatchPlatformHealthJob;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Backup\Events\BackupHasFailed;

/**
 * Una copia de seguridad falló: aviso a la campana del superadministrador, en el momento
 * (pedido 2026-12-12). El correo que traía el paquete no sale: el servidor no lo tiene
 * configurado.
 *
 * Es la mitad de la vigilancia. La otra, {@see WatchPlatformHealthJob}, se da
 * cuenta cuando la copia ni siquiera llegó a empezar, que es una falla sin evento.
 *
 * Laravel lo registra solo, por el evento que recibe `handle`: no registrarlo a mano.
 */
class NotifyBackupFailure
{
    public function handle(BackupHasFailed $event): void
    {
        $where = $event->diskName === null
            ? 'No quedó guardada en ningún lado.'
            : 'No quedó guardada en «'.BackupService::diskLabel($event->diskName).'».';

        Notification::send(Recipients::superAdmins(), new InboxNotification(
            kind: NotificationKind::Platform,
            title: 'Falló la copia de seguridad',
            body: $where.' Motivo: '.Str::limit(Str::squish($event->exception->getMessage()), 180),
            status: 'danger',
            url: BackupsPage::getUrl(panel: 'platform'),
            tenantId: null,
            actionLabel: 'Ver respaldos',
        ));
    }
}
