<?php

declare(strict_types=1);

namespace Notideus\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Notideus\Resources\EmailsResource emails()
 * @method static \Notideus\Resources\EventsResource events()
 * @method static \Notideus\Resources\ContactsResource contacts()
 * @method static \Notideus\Resources\ListsResource lists()
 * @method static \Notideus\Resources\SegmentsResource segments()
 * @method static \Notideus\Resources\BroadcastsResource broadcasts()
 * @method static \Notideus\Resources\UnsubscribeResource unsubscribe()
 * @method static \Notideus\Resources\PlansResource plans()
 * @method static \Notideus\Resources\WebhooksResource webhooks()
 * @method static \Notideus\Resources\InboundResource inbound()
 * @method static \Notideus\Resources\WhatsAppResource whatsapp()
 *
 * @see \Notideus\NotideusClient
 */
final class Notideus extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'notideus';
    }
}
