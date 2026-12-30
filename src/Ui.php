<?php

namespace FriendsOfRedaxo\JsonLdManager;

use Redaxo\Core\Http\Response;
use Redaxo\Core\View\Component\Section;
use Redaxo\Core\View\Html;

use function Redaxo\Core\View\escape;

/**
 * Small helpers for the backend pages.
 *
 * @internal
 */
final class Ui
{
    /** @param string $title plain text */
    public static function section(string $title, string $bodyHtml, string $contentHtml = ''): string
    {
        return (string) new Section($title, body: Html::raw($bodyHtml), content: Html::raw($contentHtml))->render();
    }

    /** Opening tag of an inline script that is allowed by the content security policy of the backend. */
    public static function scriptTag(): string
    {
        return '<script nonce="' . Response::getNonce() . '">';
    }

    /**
     * Editable rows of opening hours, submitted as `opening_hours[<row>][day_of_week|opens|closes]`.
     *
     * @param array<int, array{day_of_week: string, opens: string, closes: string}> $rows
     */
    public static function openingHours(array $rows): string
    {
        $rows = array_values($rows) ?: [['day_of_week' => '', 'opens' => '', 'closes' => '']];
        $html = '';
        foreach ($rows as $i => $row) {
            $html .= self::openingHoursRow((string) $i, $row);
        }

        return '<div class="jsonld-hours" data-jsonld-rows data-jsonld-next="' . count($rows) . '">'
            . '<table class="rex-table"><thead><tr><th>Wochentag(e)</th><th>Öffnet</th><th>Schließt</th><th><span class="jsonld-sr">Entfernen</span></th></tr></thead>'
            . '<tbody>' . $html . '</tbody></table>'
            . '<template>' . self::openingHoursRow('__i__', ['day_of_week' => '', 'opens' => '', 'closes' => '']) . '</template>'
            . '<button type="button" class="rex-button" data-jsonld-row-add><i class="rex-icon fa-solid fa-plus" aria-hidden="true"></i> Zeile hinzufügen</button>'
            . '<p class="jsonld-note">Mehrere Tage mit Komma trennen, zum Beispiel: Montag, Dienstag. Deutsche und englische Namen sind möglich.</p></div>';
    }

    /** @param array{day_of_week: string, opens: string, closes: string} $row */
    private static function openingHoursRow(string $index, array $row): string
    {
        $input = static fn (string $key, string $type, string $label): string => '<td><input class="rex-input" type="' . $type . '" name="opening_hours[' . $index . '][' . $key . ']" value="' . escape($row[$key]) . '" aria-label="' . $label . '" data-jsonld-hours="' . $key . '"></td>';

        return '<tr>' . $input('day_of_week', 'text', 'Wochentage') . $input('opens', 'time', 'Öffnet um') . $input('closes', 'time', 'Schließt um')
            . '<td><button type="button" class="rex-button" data-jsonld-row-remove aria-label="Zeile entfernen" title="Zeile entfernen"><i class="rex-icon fa-solid fa-trash" aria-hidden="true"></i></button></td></tr>';
    }
}
