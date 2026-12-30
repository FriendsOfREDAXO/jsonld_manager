<?php

use FriendsOfRedaxo\JsonLdManager\Ui;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Config;
use Redaxo\Core\Content\Article;
use Redaxo\Core\Content\Category;
use Redaxo\Core\Core;
use Redaxo\Core\Database\Sql;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Http\Response;
use Redaxo\Core\Security\CsrfToken;
use Redaxo\Core\View\Message;
/**
 * JSON-LD Manager - Artikel JSON-LD Vorschau
 * 
 * Zeigt für jeden Artikel den generierten JSON-LD Output an
 */
use FriendsOfRedaxo\JsonLdManager\LanguageConfig;
use FriendsOfRedaxo\JsonLdManager\JsonLdGenerator;
use FriendsOfRedaxo\JsonLdManager\DomainConfig;

use function Redaxo\Core\View\escape;

$addon = Addon::require('jsonld_manager');
$activeClangId = LanguageConfig::getActiveClangId();
$activeDomainId = DomainConfig::getActiveDomainId();
$csrfToken = CsrfToken::factory('jsonld_manager');
$csrfTokenField = $csrfToken->getHiddenField();

function jsonld_manager_custom_json_key(int $articleId, int $clangId): string {
    return JsonLdGenerator::getCustomJsonKey($articleId, $clangId);
}

/** @return array<int, array{id: int, name: string, is_main: bool}> */
function getLocalBusinessBranches(): array
{
    $activeClangId = LanguageConfig::getActiveClangId();
    $activeDomainId = DomainConfig::getActiveDomainId();

    try {
        $sql = Sql::factory();
        $checkDomainColumn = Sql::factory();
        $checkDomainColumn->setQuery('SHOW COLUMNS FROM ' . Core::TABLE_PREFIX . 'jsonld_localbusiness_branches' . ' LIKE "domain_id"');
        $hasDomainColumn = $checkDomainColumn->getRows() > 0;

        if ($hasDomainColumn && DomainConfig::isMultiDomain()) {
            $sql->setQuery('SELECT id, branch_name, is_main_branch FROM ' . Core::TABLE_PREFIX . 'jsonld_localbusiness_branches' . ' 
                           WHERE clang_id = ? AND (domain_id = ? OR domain_id IS NULL)
                           AND branch_name IS NOT NULL AND branch_name != "" 
                           AND JSON_UNQUOTE(JSON_EXTRACT(config, "$.name")) IS NOT NULL 
                           AND JSON_UNQUOTE(JSON_EXTRACT(config, "$.name")) != ""
                           ORDER BY is_main_branch DESC, branch_name ASC', [$activeClangId, $activeDomainId]);
        } else {
            $sql->setQuery('SELECT id, branch_name, is_main_branch FROM ' . Core::TABLE_PREFIX . 'jsonld_localbusiness_branches' . ' 
                           WHERE clang_id = ?
                           AND branch_name IS NOT NULL AND branch_name != "" 
                           AND JSON_UNQUOTE(JSON_EXTRACT(config, "$.name")) IS NOT NULL 
                           AND JSON_UNQUOTE(JSON_EXTRACT(config, "$.name")) != ""
                           ORDER BY is_main_branch DESC, branch_name ASC', [$activeClangId]);
        }
        $branches = [];
        while ($sql->hasNext()) {
            $branches[] = [
                'id' => (int) $sql->getValue('id'),
                'name' => (string) $sql->getValue('branch_name'),
                'is_main' => (bool) $sql->getValue('is_main_branch')
            ];
            $sql->next();
        }
        return $branches;
    } catch (Exception $e) {
        return [];
    }
}

// AJAX Handler für Filial-basiertes JSON-LD
// URL-Parameter extrahieren (für Page-Reload Feature)
$branchId = Request::request('branch_id', 'int', 0);

if (Request::request('ajax', 'string') === 'update_branch_json') {
    if (!$csrfToken->isValid()) {
        Response::sendJson(['success' => false, 'error' => 'csrf']);
        exit;
    }
    $articleId = Request::request('article_id', 'int', 0);
    $branchIdsAjax = jsonld_manager_normalize_branch_ids(Request::post('branch_ids', 'array', []));
    
    if ($articleId > 0) {
        // Branch-Auswahl für diesen Artikel speichern
        Config::set('jsonld_manager', jsonld_manager_article_branch_key($articleId, LanguageConfig::getActiveClangId()), $branchIdsAjax);
        
        // JSON-LD mit derselben Ausgabe-Pipeline wie Frontend/Backend-Vorschau generieren.
        $jsonldOutput = JsonLdGenerator::getArticleOutput(
            $articleId,
            null,
            true,
            LanguageConfig::getActiveClangId()
        );
        
        Response::sendJson([
            'success' => true,
            'jsonld' => $jsonldOutput['payload'] ?: [],
            'branch_ids' => $branchIdsAjax
        ]);
        exit;
    }
    
    Response::sendJson(['success' => false]);
    exit;
}

// Ausgewählten Artikel ID aus Request holen (GET oder POST)
$selectedArticleId = Request::request('article_id', 'int', 0);
if ($selectedArticleId === 0) {
    // Fallback: aus POST holen (nach Form-Submit)
    $selectedArticleId = Request::post('article_id', 'int', 0);
}

// Branch-Zuordnung bei Page-Reload speichern (wenn URL-Parameter vorhanden)
if ($branchId > 0 && $selectedArticleId > 0) {
    // Legacy-Kompatibilität für ältere branch_id-Reloads
    Config::set('jsonld_manager', jsonld_manager_article_branch_key($selectedArticleId, $activeClangId), [$branchId]);
}

// Funktion für hierarchische Struktur-Verarbeitung (mit Ebenen)
/**
 * @param Category|null $category
 * @param array<int, array<string, mixed>> $articles
 * @param array<int, int> $addedIds
 */
function addArticlesFromCategoryHierarchical(?Category $category, array &$articles, array &$addedIds = [], int $level = 0, ?Category $parentCategory = null): void {
    // Startartikel der Kategorie hinzufügen (nur wenn noch nicht vorhanden)
    if ($category && !in_array($category->id, $addedIds)) {
        $articles[] = [
            'id' => $category->id,
            'name' => $category->name,
            'yrewrite_title' => Addon::exists('yrewrite') ? $category->getValue('yrewrite_title') : '',
            'category' => $parentCategory ? $parentCategory->name : 'Hauptebene',
            'parent_id' => $category->parentId,
            'url' => $category->getUrl(),
            'createdate' => $category->createDate,
            'updatedate' => $category->updateDate,
            'yrewrite_description' => Addon::exists('yrewrite') ? $category->getValue('yrewrite_description') : '',
            'yrewrite_image' => Addon::exists('yrewrite') ? $category->getValue('yrewrite_image') : '',
            'status' => $category->isOnline() ? 'online' : 'offline',
            'level' => $level,
            'priority' => $category->priority
        ];
        $addedIds[] = $category->id;
    }
    
    // Normale Artikel der Kategorie hinzufügen (sortiert nach Priorität)
    $categoryArticles = $category ? $category->getArticles() : []; // Alle Artikel, auch offline
    foreach ($categoryArticles as $article) {
        if (!$article->isStartArticle() && !in_array($article->id, $addedIds)) {
            $articles[] = [
                'id' => $article->id,
                'name' => $article->name,
                'yrewrite_title' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_title') : '',
                'category' => $category->name,
                'parent_id' => $article->categoryId,
                'url' => $article->getUrl(),
                'createdate' => $article->createDate,
                'updatedate' => $article->updateDate,
                'yrewrite_description' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_description') : '',
                'yrewrite_image' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_image') : '',
                'status' => $article->isOnline() ? 'online' : 'offline',
                'level' => $level + 1, // Artikel sind eine Ebene tiefer als ihre Kategorie
                'priority' => $article->priority
            ];
            $addedIds[] = $article->id;
        }
    }
    
    // Rekursiv für Unterkategorien (sortiert nach Priorität)
    $subCategories = $category ? $category->getChildren() : [];
    usort($subCategories, function(Category $a, Category $b): int {
        return $a->priority <=> $b->priority;
    });
    
    foreach ($subCategories as $subCategory) {
        addArticlesFromCategoryHierarchical($subCategory, $articles, $addedIds, $level + 1, $category);
    }
}

// Funktion für rekursive Struktur-Verarbeitung
/**
 * @param Category|null $category
 * @param array<int, array<string, mixed>> $articles
 * @param array<int, int> $addedIds
 */
function addArticlesFromCategory(?Category $category, array &$articles, array &$addedIds = []): void {
    // Startartikel der Kategorie hinzufügen (nur wenn noch nicht vorhanden)
    if ($category && !in_array($category->id, $addedIds)) {
        $articles[] = [
            'id' => $category->id,
            'name' => $category->name,
            'yrewrite_title' => Addon::exists('yrewrite') ? $category->getValue('yrewrite_title') : '',
            'category' => $category->getParent() ? $category->getParent()->name : 'Hauptebene',
            'parent_id' => $category->parentId,
            'url' => $category->getUrl(),
            'createdate' => $category->createDate,
            'updatedate' => $category->updateDate,
            'yrewrite_description' => Addon::exists('yrewrite') ? $category->getValue('yrewrite_description') : '',
            'yrewrite_image' => Addon::exists('yrewrite') ? $category->getValue('yrewrite_image') : '',
            'status' => $category->isOnline() ? 'online' : 'offline',
            'level' => 0, // Level hinzufügen für Kompatibilität
            'priority' => $category->priority
        ];
        $addedIds[] = $category->id;
    }
    
    // Normale Artikel der Kategorie hinzufügen (nur wenn noch nicht vorhanden)
    $categoryArticles = $category ? $category->getArticles() : []; // Alle Artikel, auch offline
    foreach ($categoryArticles as $article) {
        if (!$article->isStartArticle() && !in_array($article->id, $addedIds)) {
            $articles[] = [
                'id' => $article->id,
                'name' => $article->name,
                'yrewrite_title' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_title') : '',
                'category' => $category->name,
                'parent_id' => $article->categoryId,
                'url' => $article->getUrl(),
                'createdate' => $article->createDate,
                'updatedate' => $article->updateDate,
                'yrewrite_description' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_description') : '',
                'yrewrite_image' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_image') : '',
                'status' => $article->isOnline() ? 'online' : 'offline',
                'level' => 1, // Level hinzufügen für Kompatibilität
                'priority' => $article->priority
            ];
            $addedIds[] = $article->id;
        }
    }
    
    // Rekursiv für Unterkategorien
    foreach ($category ? $category->getChildren() : [] as $subCategory) {
        addArticlesFromCategory($subCategory, $articles, $addedIds);
    }
}

// Alle Artikel laden - Domain-spezifisch bei Multi-Domain Setup
$articles = [];
$addedIds = []; // Array um Duplikate zu vermeiden

if (DomainConfig::isMultiDomain()) {
    // Bei Multi-Domain: Nur Artikel der gewählten Domain laden
    $activeDomain = DomainConfig::getActiveDomain();
    if ($activeDomain && isset($activeDomain['start_id']) && $activeDomain['start_id'] > 0) {
        $startId = (int) $activeDomain['start_id'];
        $mountId = isset($activeDomain['mount_id']) ? (int) $activeDomain['mount_id'] : 0;
        
        // Startartikel der Domain hinzufügen
        $startArticle = Article::get($startId);
        if ($startArticle) { // Auch offline Artikel
            $articles[] = [
                'id' => $startArticle->id,
                'name' => $startArticle->name,
                'yrewrite_title' => Addon::exists('yrewrite') ? $startArticle->getValue('yrewrite_title') : '',
                'category' => 'Domain-Startseite',
                'parent_id' => 0,
                'url' => $startArticle->getUrl(),
                'createdate' => $startArticle->createDate,
                'updatedate' => $startArticle->updateDate,
                'yrewrite_description' => Addon::exists('yrewrite') ? $startArticle->getValue('yrewrite_description') : '',
                'yrewrite_image' => Addon::exists('yrewrite') ? $startArticle->getValue('yrewrite_image') : '',
                'status' => $startArticle->isOnline() ? 'online' : 'offline',
                'level' => 0, // Domain-Root-Level
                'priority' => $startArticle->priority
            ];
            $addedIds[] = $startArticle->id; // Als bereits hinzugefügt markieren
        }
        
        // Unterkategorien der Domain-Startseite laden (hierarchisch)
        if ($mountId > 0) {
            $startCategory = Category::get($mountId);
            if ($startCategory) {
                addArticlesFromCategoryHierarchical($startCategory, $articles, $addedIds, 0);
            }
        } else {
            // Fallback: Unterkategorien der Startseite (hierarchisch)
            $startCategory = Category::get($startId);
            if ($startCategory) {
                foreach ($startCategory->getChildren() as $category) {
                    addArticlesFromCategoryHierarchical($category, $articles, $addedIds, 1);
                }
            }
        }
    }
} else {
    // Single-Domain: Alle Root-Kategorien laden (hierarchisch)
    $categories = Category::getRootCategories();
    
    // Kategorien nach Priorität sortieren
    usort($categories, function(Category $a, Category $b): int {
        return $a->priority <=> $b->priority;
    });
    
    // Root-Artikel hinzufügen (ohne Kategorie) - auch offline
    $rootArticles = Article::getRootArticles(); // Auch offline Artikel
    foreach ($rootArticles as $article) {
        if (!in_array($article->id, $addedIds)) {
            $articles[] = [
                'id' => $article->id,
                'name' => $article->name,
                'yrewrite_title' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_title') : '',
                'category' => 'Hauptebene',
                'parent_id' => 0,
                'url' => $article->getUrl(),
                'createdate' => $article->createDate,
                'updatedate' => $article->updateDate,
                'yrewrite_description' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_description') : '',
                'yrewrite_image' => Addon::exists('yrewrite') ? $article->getValue('yrewrite_image') : '',
                'status' => $article->isOnline() ? 'online' : 'offline',
                'level' => 0, // Root-Level
                'priority' => $article->priority
            ];
            $addedIds[] = $article->id;
        }
    }
    
    // Kategorien und ihre Artikel hierarchisch hinzufügen
    foreach ($categories as $category) {
        addArticlesFromCategoryHierarchical($category, $articles, $addedIds, 0);
    }
}

// Nur Artikel listen, deren Template in den Einstellungen für die JSON-LD-Ausgabe aktiv ist
// (gleiche Prüfung wie im Frontend, siehe Issue #21)
$articles = array_values(array_filter($articles, static function (array $listed) use ($activeClangId): bool {
    $articleObject = Article::get((int) $listed['id'], $activeClangId);
    return $articleObject instanceof Article && jsonld_is_template_output_allowed($articleObject);
}));

// Wenn kein Artikel ausgewählt, ersten nehmen
if ($selectedArticleId === 0 && !empty($articles)) {
    $selectedArticleId = (int) $articles[0]['id'];
}

// Custom JSON Form-Verarbeitung
$func = Request::request('func', 'string', '');
if ($func === 'save_custom_json') {
    if (!$csrfToken->isValid()) {
        echo Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden und erneut speichern.');
    } else {
    $customJson = Request::post('custom_json', 'string', '');
    $articleId = Request::post('article_id', 'int', 0);
    
    if ($articleId > 0) {
        if (empty(trim($customJson))) {
            // Leeres JSON = Custom JSON löschen
            Config::remove('jsonld_manager', jsonld_manager_custom_json_key($articleId, $activeClangId));
            echo Message::success('Custom JSON wurde entfernt.');
        } else {
            // JSON validieren
            json_decode($customJson);
            if (json_last_error() === JSON_ERROR_NONE) {
                Config::set('jsonld_manager', jsonld_manager_custom_json_key($articleId, $activeClangId), $customJson);
                echo Message::success('Custom JSON wurde gespeichert.');
            } else {
                echo Message::error('JSON-Syntax-Fehler: ' . json_last_error_msg());
            }
        }
    }
    }
} elseif ($func === 'disable_json') {
    if (!$csrfToken->isValid()) {
        echo Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden und erneut speichern.');
    } else {
    $articleId = Request::post('article_id', 'int', 0);
    
    if ($articleId > 0) {
        Config::set('jsonld_manager', jsonld_manager_disable_json_key($articleId, $activeClangId), true);
        echo Message::success('JSON-LD wurde für diesen Artikel deaktiviert.');
        // Sicherstellen dass die richtige article_id nach POST verwendet wird
        $selectedArticleId = $articleId;
    }
    }
} elseif ($func === 'bulk_enable' || $func === 'bulk_disable') {
    if (!$csrfToken->isValid()) {
        echo Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden und erneut speichern.');
    } else {
        // Nur Artikel aus der aktuell angezeigten Liste zulassen
        $listedIds = array_map('intval', array_column($articles, 'id'));
        $bulkIds = array_values(array_intersect(array_map('intval', Request::post('article_ids', 'array', [])), $listedIds));

        foreach ($bulkIds as $bulkId) {
            if ($func === 'bulk_disable') {
                Config::set('jsonld_manager', jsonld_manager_disable_json_key($bulkId, $activeClangId), true);
            } else {
                Config::remove('jsonld_manager', jsonld_manager_disable_json_key($bulkId, $activeClangId));
            }
        }

        if ($bulkIds) {
            echo Message::success(count($bulkIds) . ($func === 'bulk_disable' ? ' Artikel deaktiviert.' : ' Artikel aktiviert.'));
        } else {
            echo Message::warning('Keine Artikel ausgewählt.');
        }
    }
} elseif ($func === 'enable_json') {
    if (!$csrfToken->isValid()) {
        echo Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden und erneut speichern.');
    } else {
    $articleId = Request::post('article_id', 'int', 0);
    
    if ($articleId > 0) {
        Config::remove('jsonld_manager', jsonld_manager_disable_json_key($articleId, $activeClangId));
        echo Message::success('JSON-LD wurde für diesen Artikel wieder aktiviert.');
        // Sicherstellen dass die richtige article_id nach POST verwendet wird
        $selectedArticleId = $articleId;
    }
    }
}

// Ausgewählten Artikel finden
$selectedArticle = null;
foreach ($articles as $article) {
    if ($article['id'] == $selectedArticleId) {
        $selectedArticle = $article;
        break;
    }
}

// Artikel-Liste vorab generieren
$articleListRows = '';

foreach ($articles as $article) {
    $isActive = $article['id'] == $selectedArticleId;
    $articlePath = '/';
    if (!empty($article['url'])) {
        $parsedPath = parse_url((string) $article['url'], PHP_URL_PATH);
        if (is_string($parsedPath) && $parsedPath !== '') {
            $articlePath = $parsedPath;
        }
    }
    
    // Hierarchie-Einrückung basierend auf Level
    $level = isset($article['level']) ? (int) $article['level'] : 0;
    $levelClass = $level > 0 ? ' article-level-' . $level : '';
    
    // Prüfen ob Custom JSON für diesen Artikel existiert
    $hasCustomJson = JsonLdGenerator::hasCustomJson((int) $article['id'], $activeClangId);
    $isJsonDisabled = JsonLdGenerator::isArticleJsonDisabled((int) $article['id'], $activeClangId);
    
    // Anzahl zusätzlicher Nicht-Hauptstandortn ermitteln
    $assignedBranchIds = JsonLdGenerator::getArticleBranchIds((int) $article['id'], $activeClangId);
    $nonMainBranchCount = 0;
    if (!empty($assignedBranchIds)) {
        // Prüfen wie viele zugeordnete Standorte keine Hauptstandort sind
        try {
            $branchSql = Sql::factory();
            $branchSql->setQuery(
                'SELECT is_main_branch FROM ' . Core::TABLE_PREFIX . 'jsonld_localbusiness_branches' . ' WHERE id IN (' . implode(',', array_fill(0, count($assignedBranchIds), '?')) . ') AND clang_id = ?',
                array_merge($assignedBranchIds, [$activeClangId])
            );
            while ($branchSql->hasNext()) {
                if (!$branchSql->getValue('is_main_branch')) {
                    $nonMainBranchCount++;
                }
                $branchSql->next();
            }
        } catch (Exception $e) {
            // Fehler ignorieren
        }
    }
    
    // Icon-Farben je nach aktivem Status anpassen
    $iconColorClass = $isActive ? 'text-white' : '';
    
    $statusIndicators = '';
    
    // Online/Offline Status hinzufügen
    if ($article['status'] === 'offline') {
        $statusIndicators .= '<span class="article-status status-offline" role="img" title="Artikel ist offline" aria-label="Artikel ist offline"><i class="rex-icon fa-solid fa-eye-slash"></i></span>';
    }
    
    if ($isJsonDisabled) {
        $statusIndicators .= '<span class="article-status status-disabled" role="img" title="JSON-LD deaktiviert" aria-label="JSON-LD deaktiviert"><i class="rex-icon fa-solid fa-power-off"></i></span>';
    } elseif ($hasCustomJson) {
        $statusIndicators .= '<span class="article-status status-custom" role="img" title="Custom JSON aktiv" aria-label="Custom JSON aktiv"><i class="rex-icon fa-solid fa-sliders"></i></span>';
    }
    
    // Icon für Non-Hauptstandort hinzufügen
    if ($nonMainBranchCount > 0) {
        for ($i = 0; $i < $nonMainBranchCount; $i++) {
            $statusIndicators .= '<span class="article-status status-branch" role="img" title="Zusätzlicher Standort zugeordnet" aria-label="Zusätzlicher Standort zugeordnet"><i class="rex-icon fa-solid fa-location-dot"></i></span>';
        }
    }
    
    $articleHref = escape(Url::backendPage('jsonld_manager/article', ['clang' => $activeClangId, 'article_id' => $article['id']]));
    $articleListRows .= '<tr class="article-row' . ($isActive ? ' active' : '') . ($isJsonDisabled ? ' article-json-disabled' : '') . $levelClass . '" data-jsonld-href="' . $articleHref . '">
                            <td class="article-select"><input type="checkbox" form="jsonld-bulk-form" name="article_ids[]" value="' . (int) $article['id'] . '" aria-label="Artikel ' . (int) $article['id'] . ' auswählen"></td>
                            <td>
                                <a class="article-name" href="' . $articleHref . '"' . ($isActive ? ' aria-current="true"' : '') . '>' . htmlspecialchars($article['yrewrite_title'] ?: $article['name']) . '</a>
                                <span class="article-path">[ID: ' . (int) $article['id'] . '] ' . htmlspecialchars($articlePath) . '</span>
                            </td>
                            <td class="jsonld-end">' . ($statusIndicators ? '<span class="article-icons">' . $statusIndicators . '</span>' : '') . '</td>
                        </tr>';
}

if (empty($articles)) {
    $articleListRows = '<tr><td colspan="3"><em>Keine Artikel gefunden. Prüfen Sie in den Einstellungen, ob die automatische Ausgabe aktiv und Templates ausgewählt sind.</em></td></tr>';
}

// HTML in String sammeln für Fragment-System
$content = LanguageConfig::renderClangTabs($activeClangId) . '';

$jsonLdOutput = '';
$isCustomJson = false;
$isJsonDisabled = false;
$customJsonRaw = '';

if ($selectedArticle) {
    $customJsonRaw = JsonLdGenerator::getCustomJson((int) $selectedArticleId, $activeClangId);
    $branchOverride = $branchId > 0 ? [$branchId] : null;
    $articleOutput = JsonLdGenerator::getArticleOutput(
        (int) $selectedArticleId,
        $branchOverride,
        true,
        $activeClangId
    );

    $isJsonDisabled = $articleOutput['disabled'];
    $isCustomJson = $articleOutput['custom'];

    if ($isJsonDisabled) {
        $jsonLdOutput = '// JSON-LD ist für diesen Artikel deaktiviert';
    } elseif ($articleOutput['error']) {
        $jsonLdOutput = '// JSON-LD Fehler: ' . $articleOutput['error'];
    } else {
        $jsonLdOutput = $articleOutput['json'];
    }
}

// JSON-LD Preview Content
$jsonPreviewContent = '';
if ($selectedArticle && $jsonLdOutput) {
    $jsonPreviewContent = htmlspecialchars($jsonLdOutput);
} else {
    if (!$selectedArticle) {
        $jsonPreviewContent = 'Bitte wählen Sie einen Artikel aus der Liste links aus.';
    } else {
        $jsonPreviewContent = 'Kein JSON-LD für diesen Artikel generiert.' . "\n" . 'Überprüfen Sie die Schema-Konfigurationen.';
    }
}

$content = LanguageConfig::renderClangTabs($activeClangId) . '

<div class="jsonld-cols">
    <div class="jsonld-col-6">
        <div class="rex-section">
            <header class="rex-section-header">
                <h2 class="rex-section-title">Artikel auswählen (' . count($articles) . ')</h2>
            </header>
            <div class="rex-section-body">
                <form id="jsonld-bulk-form" method="post" class="jsonld-bulk-actions" hidden>
                    ' . $csrfTokenField . '
                    <button type="submit" name="func" value="bulk_enable" class="rex-button" data-size="sm"><i class="rex-icon fa-solid fa-check"></i> <span class="jsonld-bulk-count"></span> aktivieren</button>
                    <button type="submit" name="func" value="bulk_disable" class="rex-button" data-size="sm"><i class="rex-icon fa-solid fa-power-off"></i> <span class="jsonld-bulk-count"></span> deaktivieren</button>
                </form>
                <table class="rex-table article-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" aria-label="Alle auswählen" data-jsonld-call="jsonldBulkToggleAll"></th>
                            <th>Artikel</th>
                            <th class="jsonld-end">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        ' . $articleListRows . '
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    
    <div class="jsonld-col-6 jsonld-preview-col">
        <div class="jsonld-preview-sticky">
            <!-- Action Buttons -->
            ' . ($selectedArticle ? '
            <div class="json-actions">
                <!-- Alles rechtsbündig: Buttons oben, Select darunter -->
                <div class="jsonld-actions">
                    <!-- Buttons rechtsbündig -->
                    <div class="jsonld-inline">
                        ' . ($isJsonDisabled ? '
                        <form class="jsonld-inline-form" method="post">
                            ' . $csrfTokenField . '
                            <input type="hidden" name="func" value="enable_json">
                            <input type="hidden" name="article_id" value="' . $selectedArticleId . '">
                            <input type="hidden" name="domain_id" value="' . $activeDomainId . '">
                            <button type="submit" class="rex-button" data-variant="primary">
                                <i class="rex-icon fa-solid fa-check"></i> JSON aktivieren
                            </button>
                        </form>' : '
                        <form class="jsonld-inline-form" method="post">
                            ' . $csrfTokenField . '
                            <input type="hidden" name="func" value="disable_json">
                            <input type="hidden" name="article_id" value="' . $selectedArticleId . '">
                            <input type="hidden" name="domain_id" value="' . $activeDomainId . '">
                            <button type="submit" class="rex-button">
                                <i class="rex-icon fa-solid fa-power-off"></i> JSON deaktivieren
                            </button>
                        </form>') . '
                        <button type="button" 
                                class="rex-button" 
                                data-jsonld-call="toggleCustomJsonEditor">
                            <i class="rex-icon fa-solid fa-sliders"></i> Custom JSON ' . ($isCustomJson ? '✓' : '') . '
                        </button>
                        <a href="https://search.google.com/test/rich-results?url=' . rawurlencode(DomainConfig::getSafeArticleUrl($selectedArticleId, $activeClangId)) . '"
                           target="_blank" 
                           class="rex-button" data-variant="primary">
                            <i class="rex-icon fa-solid fa-arrow-up-right-from-square"></i> Google Rich Results Test
                        </a>
                    </div>
                    
                    <!-- LocalBusiness-Zuordnung für den ausgewählten Artikel -->
                    ' . (function() use ($selectedArticleId, $branchId, $activeClangId): string {
                        $branches = getLocalBusinessBranches();
                            if (count($branches) > 1) {
                            $savedBranchIds = [];
                                $savedBranchIds = JsonLdGenerator::resolveBranchIdsForArticle((int) $selectedArticleId, $activeClangId);
                            $effectiveBranchIds = $savedBranchIds;
                            if ($branchId > 0 && !in_array($branchId, $effectiveBranchIds)) {
                                $effectiveBranchIds[] = $branchId;
                            }
                            $branchOptions = '';
                            foreach ($branches as $branch) {
                                $isMain = $branch['is_main'] ? ' (Hauptstandort)' : '';
                                $selected = in_array($branch['id'], $effectiveBranchIds) ? ' selected' : '';
                                $branchOptions .= '<option value="' . $branch['id'] . '" data-is-main="' . ($branch['is_main'] ? '1' : '0') . '"' . $selected . '>' . htmlspecialchars($branch['name']) . $isMain . '</option>';
                            }
                            return '<div>
                                        <label class="rex-field-label" for="branch-selector">LocalBusiness-Standorte für diesen Artikel</label>
                                        <div class="jsonld-inline">
                                            <select id="branch-selector" class="rex-input" data-rex-select data-rex-select-search multiple>
                                            ' . $branchOptions . '
                                            </select>
                                            <button type="button" class="rex-button" data-variant="primary" data-size="sm" id="branch-save-button" data-jsonld-call="saveBranchSelection">
                                                Speichern
                                            </button>
                                            <span id="branch-save-status" class="jsonld-ok" role="status"></span>
                                        </div>
                                        <small class="rex-field-note">Artikel links auswählen, hier einen oder mehrere Standorte wählen und speichern.</small>
                                    </div>';
                        }
                        if (count($branches) === 1) {
                            return '<div class="rex-field-note rex-u-text-muted">Der einzige verfügbare LocalBusiness-Standort wird automatisch verwendet.</div>';
                        }
                        return '';
                    })() . '
                </div>
            </div>
            ' . ($isCustomJson ? '
            <div class="rex-alert" data-variant="warning">
                <strong><i class="rex-icon fa-solid fa-triangle-exclamation"></i> Custom JSON aktiv:</strong> 
                Ihr eigenes JSON überschreibt die automatische Generierung.
            </div>' : '') . '
            ' . ($isJsonDisabled ? '
            <div class="rex-alert" data-variant="error">
                <strong><i class="rex-icon fa-solid fa-ban"></i> JSON-LD deaktiviert:</strong> 
                Für diesen Artikel wird kein JSON-LD ausgegeben.
            </div>' : '') . '
            
            <!-- JSON-LD Output -->
            ' . '
            <!-- Custom JSON Editor (initially hidden) -->
            <div hidden id="custom-json-editor">
                <div class="rex-section" data-variant="warning">
                    <div class="rex-section-header">
                        <strong>Custom JSON-LD Override</strong>
                        <button type="button" class="jsonld-close" aria-label="Schließen" data-jsonld-call="toggleCustomJsonEditor">×</button>
                    </div>
                    <div class="rex-section-body">
                        ' . ($isJsonDisabled ? '
                        <div class="rex-alert" data-variant="info">JSON-LD ist für diesen Artikel deaktiviert. Aktivieren Sie es zuerst, um Custom JSON zu verwenden.</div>' : '
                        <form id="custom-json-form" method="post">
                            ' . $csrfTokenField . '
                            <input type="hidden" name="func" value="save_custom_json">
                            <input type="hidden" name="article_id" value="' . $selectedArticleId . '">
                            <input type="hidden" name="domain_id" value="' . $activeDomainId . '">
                            <textarea name="custom_json" aria-label="Eigenes JSON-LD" 
                                      id="custom-json-textarea" 
                                      class="jsonld-code rex-input" 
                                      rows="8" 
                                      placeholder="Geben Sie hier Ihr eigenes JSON-LD ein..."
                                     >' . htmlspecialchars($customJsonRaw) . '</textarea>
                            <div class="jsonld-inline jsonld-inline-end">
                                <button type="button" class="rex-button" data-size="sm" data-jsonld-call="toggleCustomJsonEditor">Abbrechen</button>
                                ' . ($isCustomJson ? '<button type="button" class="rex-button" data-variant="danger" data-size="sm" data-jsonld-call="deleteCustomJson">Löschen</button>' : '') . '
                                <button type="submit" class="rex-button" data-variant="primary" data-size="sm">Speichern</button>
                            </div>
                        </form>') . '
                    </div>
                </div>
            </div>
            ' . '
            
            <pre id="json-preview">' . $jsonPreviewContent . '</pre>
        </div>
    </div>
</div>

' . Ui::scriptTag() . '
function jsonldBulkUpdate() {
    var n = document.querySelectorAll(".article-select input:checked").length;
    document.getElementById("jsonld-bulk-form").hidden = n === 0;
    document.querySelectorAll(".jsonld-bulk-count").forEach(function (el) { el.textContent = n; });
}
function jsonldBulkToggleAll(box) {
    var checked = box.checked;
    document.querySelectorAll(".article-select input").forEach(function (c) { c.checked = checked; });
    jsonldBulkUpdate();
}
document.querySelectorAll(".article-select input").forEach(function (c) { c.addEventListener("change", jsonldBulkUpdate); });

function toggleCustomJsonEditor() {
    var editor = document.getElementById("custom-json-editor");
    editor.hidden = !editor.hidden;
    if (!editor.hidden) {
        document.getElementById("custom-json-textarea")?.focus();
    }
}

function deleteCustomJson() {
    if (confirm("Möchten Sie das Custom JSON wirklich löschen? Die automatische JSON-LD Generierung wird wieder aktiviert.")) {
        // Textarea leeren und Form absenden
        document.getElementById("custom-json-textarea").value = "";
        document.getElementById("custom-json-form").submit();
    }
}

function saveBranchSelection() {
    const branchSelect = document.getElementById("branch-selector");
    const saveButton = document.getElementById("branch-save-button");
    const selectedBranchIds = branchSelect ? Array.from(branchSelect.selectedOptions).map(option => option.value) : [];
    const articleId = ' . ($selectedArticleId ?: 0) . ';
    
    if (articleId > 0) {
        const formData = new FormData();
        const csrfField = document.querySelector("input[name=\"' . CsrfToken::PARAM . '\"]");

        if (csrfField) {
            formData.append(csrfField.name, csrfField.value);
        }

        formData.append("ajax", "update_branch_json");
        formData.append("article_id", articleId);
        selectedBranchIds.forEach(branchId => {
            formData.append("branch_ids[]", branchId);
        });

        document.getElementById("branch-save-status").textContent = "";
        if (saveButton) {
            saveButton.disabled = true;
            saveButton.textContent = "Speichert...";
        }

        fetch(window.location.href, {
            method: "POST",
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            if (!data.success) {
                throw new Error(data.error || "save_failed");
            }

            const preview = document.getElementById("json-preview");
            if (preview && data.jsonld) {
                preview.textContent = JSON.stringify(data.jsonld, null, 2);
            }

            updateArticleBranchIcon(selectedBranchIds);

            document.getElementById("branch-save-status").textContent = "Gespeichert";
        })
        .catch(() => {
            alert("Fehler beim Speichern der LocalBusiness-Standorte.");
        })
        .finally(() => {
            if (saveButton) {
                saveButton.disabled = false;
                saveButton.textContent = "Speichern";
            }
        });
    }
}

function updateArticleBranchIcon(selectedBranchIds) {
    const activeRow = document.querySelector(".article-row.active");
    const branchSelect = document.getElementById("branch-selector");
    if (!activeRow || !branchSelect) {
        return;
    }

    const selectedOptions = Array.from(branchSelect.selectedOptions);
    const nonMainBranchCount = selectedOptions.filter(option => option.dataset.isMain !== "1").length;
    let iconsContainer = activeRow.querySelector(".article-icons");
    const existingBranchIcons = activeRow.querySelectorAll(".status-branch");

    existingBranchIcons.forEach(icon => icon.remove());

    if (nonMainBranchCount > 0) {
        if (!iconsContainer) {
            const statusCell = activeRow.querySelector("td.jsonld-end");
            if (!statusCell) {
                return;
            }
            iconsContainer = document.createElement("span");
            iconsContainer.className = "article-icons";
            statusCell.appendChild(iconsContainer);
        }

        for (let i = 0; i < nonMainBranchCount; i++) {
            const branchIcon = document.createElement("span");
            branchIcon.className = "article-status status-branch";
            branchIcon.title = "Zusätzlicher Standort zugeordnet";
            branchIcon.setAttribute("role", "img");
            branchIcon.setAttribute("aria-label", branchIcon.title);
            branchIcon.innerHTML = "<i class=\"rex-icon fa-solid fa-location-dot\"></i>";
            iconsContainer.appendChild(branchIcon);
        }
    }

    if (iconsContainer && !iconsContainer.children.length) {
        iconsContainer.remove();
    }
}

</script>' : '') . '';

// Fragment mit Section-Header erzeugen
echo $content;
