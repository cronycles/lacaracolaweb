<?php

declare(strict_types=1);

namespace App\Services;

class BookingTermsSnapshotService
{
    /**
     * @return array{locale: string, version: string, sections: list<array{title: string, text: string}>}
     */
    public function create(string $locale, int $freeCancellationDays): array
    {
        $previousLocale = app()->getLocale();
        app()->setLocale($locale);

        try {
            $rulesUrl = route_locale('rules');
            $sections = array_values(array_map(
                fn (array $section): array => [
                    'title' => (string) __($section['title_key']),
                    'text' => (string) __($section['text_key'], [
                        'rules_url' => $rulesUrl,
                        'free_cancellation_days' => $freeCancellationDays,
                    ]),
                ],
                (array) config('apartment.terms', []),
            ));
        } finally {
            app()->setLocale($previousLocale);
        }

        $canonicalSections = array_map(function (array $section): array {
            ksort($section, SORT_STRING);

            return $section;
        }, $sections);
        $content = json_encode($canonicalSections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'locale' => $locale,
            'version' => hash('sha256', $content),
            'sections' => $sections,
        ];
    }
}
