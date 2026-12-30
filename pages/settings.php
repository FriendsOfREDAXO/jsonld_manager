<?php

use FriendsOfRedaxo\JsonLdManager\DomainConfig;
use Redaxo\Core\Config;
use Redaxo\Core\Content\Template;
use Redaxo\Core\Form\FieldRow;
use Redaxo\Core\Form\Widget\CheckboxInput;
use Redaxo\Core\Form\Widget\SelectInput;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Security\CsrfToken;
use Redaxo\Core\View\Component\Breakpoint;
use Redaxo\Core\View\Component\Button;
use Redaxo\Core\View\Component\ButtonVariant;
use Redaxo\Core\View\Component\Grid;
use Redaxo\Core\View\Component\GridColumn;
use Redaxo\Core\View\Component\GridColumnRule;
use Redaxo\Core\View\Component\Section;
use Redaxo\Core\View\Html;
use Redaxo\Core\View\Message;

use function Redaxo\Core\View\escape;

/**
 * JSON-LD Manager - Einstellungen
 *
 * Globale Einstellungen inkl. Template-Auswahl, bei mehreren Domains je Domain.
 */

$activeDomainId = DomainConfig::getActiveDomainId();
$isMultiDomain = DomainConfig::isMultiDomain();
$configKey = $isMultiDomain ? 'global_settings_domain_' . $activeDomainId : 'global_settings';
$csrfToken = CsrfToken::factory('jsonld_manager_settings');

$availableTemplates = array_map(static fn (Template $template): string => $template->name, Template::getAll());
asort($availableTemplates, SORT_NATURAL | SORT_FLAG_CASE);

if ('update_settings' === Request::post('func', 'string')) {
    if (!$csrfToken->isValid()) {
        echo Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden.');
    } else {
        // only keys of existing templates are stored
        $enabledKeys = array_values(array_intersect(array_keys($availableTemplates), Request::post('template_keys', 'array', [])));

        Config::set('jsonld_manager', $configKey, [
            'settings' => [
                'auto_output' => 1 === Request::post('auto_output', 'int', 0),
                'debug_mode' => 1 === Request::post('debug_mode', 'int', 0),
            ],
            'templates' => [
                'enabled_keys' => $enabledKeys,
            ],
        ]);

        echo Message::success($isMultiDomain
            ? 'Einstellungen für die Domain ' . escape((string) (DomainConfig::getActiveDomain()['domain'] ?? 'Standard')) . ' wurden gespeichert.'
            : 'Einstellungen wurden gespeichert.');
        if ([] === $enabledKeys) {
            echo Message::warning('Es ist kein Template ausgewählt. Ohne Auswahl wird auf der Website kein JSON-LD ausgegeben.');
        }
    }
}

$config = (array) Config::get('jsonld_manager', $configKey, []);
if ([] === $config && $isMultiDomain) {
    $config = (array) Config::get('jsonld_manager', 'global_settings', []);
}
$settings = (array) ($config['settings'] ?? []);
$selectedKeys = array_values(array_filter((array) ($config['templates']['enabled_keys'] ?? []), is_string(...)));

$general = new Section('Grundeinstellungen', body: Html::raw(
    new FieldRow(
        new CheckboxInput('auto_output', 'JSON-LD automatisch ausgeben', (bool) ($settings['auto_output'] ?? true), switch: true),
        note: 'JSON-LD wird in den ausgewählten Templates automatisch in den Seitenkopf eingefügt.',
    )->render()
    . new FieldRow(
        new CheckboxInput('debug_mode', 'Debug-Informationen anzeigen', (bool) ($settings['debug_mode'] ?? false), switch: true),
        note: 'Zeigt das ausgegebene JSON-LD als Overlay auf der Website. Sichtbar nur für angemeldete Backend-Benutzer.',
    )->render(),
))->render();

$templates = new Section('Templates', body: Html::raw(
    [] === $availableTemplates
        ? Message::info('Es sind keine Templates vorhanden.')
        : new FieldRow(
            new SelectInput('template_keys', $availableTemplates, $selectedKeys, id: 'jsonld-template-select', multiple: true),
            label: 'Templates für JSON-LD',
            note: 'JSON-LD wird nur auf Seiten mit diesen Templates ausgegeben.',
        )->render(),
))->render();

if ($isMultiDomain) {
    echo DomainConfig::renderDomainTabs($activeDomainId);
}

echo '<form method="post">'
    . '<input type="hidden" name="func" value="update_settings">'
    . '<input type="hidden" name="domain_id" value="' . (int) $activeDomainId . '">'
    . $csrfToken->getHiddenField()
    . new Grid([
        new GridColumn(Html::raw($general), [new GridColumnRule(Breakpoint::Lg, width: 6)]),
        new GridColumn(Html::raw($templates), [new GridColumnRule(Breakpoint::Lg, width: 6)]),
    ])->render()
    . '<div class="rex-section rex-section-footer jsonld-footer">'
    . new Button('Speichern', variant: ButtonVariant::Primary, accesskey: 'save', type: 'submit')->render()
    . '</div>'
    . '</form>';
