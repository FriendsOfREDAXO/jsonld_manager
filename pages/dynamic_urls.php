<?php

use FriendsOfRedaxo\JsonLdManager\Ui;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Core;
use Redaxo\Core\Database\Sql;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Http\Response;
use Redaxo\Core\View\Message;

use function Redaxo\Core\View\escape;

if (!Addon::exists('url')) {
    Response::sendRedirect(Url::backendPage('jsonld_manager/article'));
}

// Konfigurationsmodus prüfen
$func = Request::get('func', 'string');
$profileId = Request::get('profile_id', 'int');

if ($func === 'edit' && $profileId > 0) {
    // Konfigurationsseite für spezifisches URL-Profil
    include __DIR__ . '/dynamic_urls_edit.php';
    return;
}

// Hauptübersicht der URL-Profile
$profiles = Sql::factory()->getArray('SELECT id, namespace, table_name FROM ' . Core::TABLE_PREFIX . 'url_generator_profile' . ' ORDER BY namespace');

if (count($profiles) > 0) {
    
    // Tabelle der URL-Profile
    $content = '<table class="rex-table">';
    $content .= '<thead><tr>';
    $content .= '<th>Namespace</th>';
    $content .= '<th>YForm Tabelle</th>';
    $content .= '<th class="jsonld-end">JSON-LD Status</th>';
    $content .= '<th class="jsonld-end">Aktion</th>';
    $content .= '</tr></thead><tbody>';
    
    foreach ($profiles as $profile) {
        // Korrigiere Tabellenname (entferne 1_xxx_ Prefix)
        $realTableName = str_replace('1_xxx_', '', (string) ($profile['table_name'] ?? ''));
        
        // Prüfe ob Mapping existiert
        $mappingExists = Sql::factory()->getArray(
            'SELECT id FROM ' . Core::TABLE_PREFIX . 'jsonld_url_profile_mappings' . ' WHERE url_profile_id = ?',
            [$profile['id']]
        );
        
        $status = count($mappingExists) > 0 
            ? '<span class="rex-badge" data-variant="success">Konfiguriert</span>'
            : '<span class="rex-badge" data-variant="warning">Nicht konfiguriert</span>';
            
        $editUrl = Url::currentBackendPage([
            'func' => 'edit',
            'profile_id' => $profile['id']
        ]);
        
        $content .= '<tr>';
        $content .= '<td>' . escape($profile['namespace']) . '</td>';
        $content .= '<td>' . escape($realTableName) . '</td>';
        $content .= '<td class="jsonld-end">' . $status . '</td>';
        $content .= '<td class="jsonld-end"><a href="' . $editUrl . '" class="rex-button" data-size="sm"><i class="rex-icon fa-solid fa-pen"></i> Konfigurieren</a></td>';
        $content .= '</tr>';
    }
    
    $content .= '</tbody></table>';

    echo Ui::section('URL-Profile', '', $content);
} else {
    echo Message::info('Es sind noch keine URL-Profile angelegt.');
}
