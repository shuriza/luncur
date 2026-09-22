<?php

namespace App\Services;

/**
 * Reads TXT records from DNS.
 *
 * This exists so domain ownership is proven by observation, never by the user's
 * word. The return type keeps "the lookup could not run" separate from "the
 * lookup ran and found nothing": conflating them would let a broken resolver
 * look like a failed verification, and a caller must never treat a failure to
 * look as a reason to believe a claim.
 */
class DnsTxtResolver
{
    /**
     * @return list<string>|null `null` when DNS could not be queried at all
     */
    public function txtRecords(string $name): ?array
    {
        if (! function_exists('dns_get_record')) {
            return null;
        }

        $records = @dns_get_record($name, DNS_TXT);

        if ($records === false) {
            return null;
        }

        $values = [];

        foreach ($records as $record) {
            // Windows and Unix PHP builds disagree on which key holds the
            // payload, and long values are split into chunks.
            if (isset($record['entries']) && is_array($record['entries'])) {
                $values[] = implode('', array_map(strval(...), $record['entries']));

                continue;
            }

            if (isset($record['txt'])) {
                $values[] = (string) $record['txt'];
            }
        }

        return $values;
    }
}
