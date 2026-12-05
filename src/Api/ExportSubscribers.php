<?php

namespace ErnestDefoe\Herald\Api;

use ErnestDefoe\Herald\Subscriber;
use Laminas\Diactoros\Response\TextResponse;
use Psr\Http\Message\ResponseInterface;

/**
 * Every guest subscriber as CSV. Read from the database in chunks of 500;
 * the file itself is a few dozen bytes a subscriber.
 */
class ExportSubscribers
{
    private const COLUMNS = ['email', 'status', 'subscribed_at', 'confirmed_at', 'unsubscribed_at', 'locale'];

    /** The permission is checked by SubscriberResource's `export` endpoint. */
    public function respond(): ResponseInterface
    {
        $csv = $this->line(self::COLUMNS);

        Subscriber::query()->orderBy('id')->chunk(500, function ($subscribers) use (&$csv) {
            foreach ($subscribers as $s) {
                // A leading = + - @ would be a formula to a spreadsheet.
                $email = preg_match('/^[=+\-@]/', $s->email) ? "'".$s->email : $s->email;
                $csv .= $this->line([$email, $s->status(), $s->created_at?->toIso8601String(), $s->confirmed_at?->toIso8601String(), $s->unsubscribed_at?->toIso8601String(), $s->locale]);
            }
        });

        return new TextResponse($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="newsletter-subscribers.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param list<string|null> $fields */
    private function line(array $fields): string
    {
        // Quoted only where needed, like fputcsv.
        return implode(',', array_map(fn ($field) => preg_match('/[",\s]/', (string) $field) ? '"'.str_replace('"', '""', (string) $field).'"' : (string) $field, $fields))."\n";
    }
}
