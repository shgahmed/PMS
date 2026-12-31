<?php

namespace Modules\Core\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Something that needs a person's attention. Only the facts are stored (kind + params), the words are made
 * in the reader's language by the page, so one alert reads right in English and in Bangla.
 */
class Alert extends Notification
{
    /**
     * @param  string  $kind  e.g. tasks_overdue, bills_overdue, complaints_stale
     * @param  string  $level  warn | critical
     * @param  array<string, mixed>  $params  numbers / names for the sentence
     * @param  string  $key  one alert per person per key (so a daily job does not repeat itself)
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $level,
        public readonly array $params,
        public readonly ?string $url,
        public readonly string $key,
        public readonly ?int $buildingId = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind, 'level' => $this->level, 'params' => $this->params,
            'url' => $this->storedUrl(), 'key' => $this->key, 'building_id' => $this->buildingId,
        ];
    }

    /** Keep only the path of our own links, so an alert made on one host (LAN or NAT) opens on the other. */
    private function storedUrl(): ?string
    {
        $root = rtrim(url('/'), '/').'/';

        return $this->url !== null && str_starts_with($this->url, $root)
            ? '/'.ltrim(substr($this->url, strlen($root)), '/')
            : $this->url;
    }
}
