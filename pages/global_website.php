<?php

use Redaxo\Core\Http\Response;
use FriendsOfRedaxo\JsonLdManager\Ui;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Language\Language;
use Redaxo\Core\Security\CsrfToken;
use Redaxo\Core\View\Message;
/**
 * JSON-LD Manager - WebSite Schema
 */
use FriendsOfRedaxo\JsonLdManager\JsonLdGenerator;
use FriendsOfRedaxo\JsonLdManager\LanguageConfig;
use FriendsOfRedaxo\JsonLdManager\DomainConfig;
use FriendsOfRedaxo\JsonLdManager\CustomJsonLdHelper;

$websiteAction = Request::post('website_action', 'string', '');
$websiteSaveError = '';
$currentClang = Language::get((int) Language::getCurrentId());
$autoLanguageCode = $currentClang instanceof Language ? (string) $currentClang->code : 'de';
$addon = Addon::require('jsonld_manager');
$activeClangId = LanguageConfig::getActiveClangId();
$activeDomainId = DomainConfig::getActiveDomainId();
$csrfToken = CsrfToken::factory('jsonld_manager_global_website');
$csrfTokenField = $csrfToken->getHiddenField();

// Website-URL basierend auf aktiver Domain ermitteln
function getWebsiteUrlForDomain(?int $domainId = null): string {
    if (DomainConfig::isMultiDomain() && $domainId) {
        $activeDomain = DomainConfig::getActiveDomain();
        if ($activeDomain && isset($activeDomain['domain'])) {
            $domain = (string) $activeDomain['domain'];
            // Prüfen ob Domain bereits Protokoll enthält
            if (strpos($domain, 'http') !== 0) {
                // Prüfen ob https oder http
                $protocol = (strpos($domain, 'local') !== false) ? 'http://' : 'https://';
                return rtrim($protocol . $domain, '/');
            }
            return rtrim($domain, '/');
        }
    }
    return Url::absoluteBase();
}

if ($websiteAction === 'save') {
    if (!$csrfToken->isValid()) {
        echo Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden.');
    } else {
    $searchEnabled = Request::post('search_enabled', 'int', 0);
    $searchUrl = trim(Request::post('search_url', 'string', ''));

    if ($searchEnabled) {
        if ($searchUrl === '') {
            $websiteSaveError = 'Bitte eine Such-URL angeben, wenn die Suchfunktion aktiviert ist.';
        } elseif (strpos($searchUrl, '{search_term_string}') === false) {
            $websiteSaveError = 'Die Such-URL muss den Platzhalter {search_term_string} enthalten.';
        }
    }

    $customJsonRaw = Request::post('website_custom_jsonld_raw', 'string', '');
    $customJsonResult = CustomJsonLdHelper::parseCustomObject($customJsonRaw);
    if (!empty($customJsonResult['errors'])) {
        $websiteSaveError = implode(' ', $customJsonResult['errors']);
    }

    $config = [
        'name' => Request::post('website_name', 'string', ''),
        'url' => Request::post('website_url', 'string', ''),
        'description' => Request::post('website_description', 'string', ''),
        'breadcrumb_home_name' => trim(Request::post('breadcrumb_home_name', 'string', '')),
        'potentialAction' => [
            'target' => $searchUrl,
            'enabled' => $searchEnabled,
        ],
        'custom_jsonld_raw' => $customJsonResult['raw'],
        'custom_jsonld' => $customJsonResult['data'],
    ];

    if ($websiteSaveError === '') {
        // Domain + Sprach-spezifische Konfiguration speichern
        if (DomainConfig::isMultiDomain()) {
            $configKey = 'website_schema_domain_' . $activeDomainId . '_clang_' . $activeClangId;
            $addon->setConfig($configKey, $config);
        } else {
            LanguageConfig::setLocalizedConfig($addon, 'website_schema', $activeClangId, $config);
        }
        echo Message::success('WebSite Schema wurde gespeichert.');
        if (!empty($customJsonResult['warnings'])) {
            echo Message::warning(implode(' ', $customJsonResult['warnings']));
        }
    } else {
        echo Message::error($websiteSaveError);
    }
    }
}

// Domain + Sprach-spezifische Konfiguration laden
if (DomainConfig::isMultiDomain()) {
    $configKey = 'website_schema_domain_' . $activeDomainId . '_clang_' . $activeClangId;
    $websiteConfig = $addon->getConfig($configKey, []);
    // Fallback zu sprachspezifischer Konfiguration wenn domain-spezifische nicht existiert
    if (empty($websiteConfig)) {
        $websiteConfig = LanguageConfig::getLocalizedConfig($addon, 'website_schema', $activeClangId, []);
    }
} else {
    $websiteConfig = LanguageConfig::getLocalizedConfig($addon, 'website_schema', $activeClangId, []);
}

// Funktion zur Generierung der Website JSON-LD Daten
/**
 * @param array<string, mixed> $websiteConfig
 * @return array<string, mixed>|null
 */
function generateWebsiteJsonLd(array $websiteConfig, string $autoLanguageCode): ?array {
    if (empty($websiteConfig)) {
        return null;
    }
    
    $jsonld = [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite'
    ];
    
    if (!empty($websiteConfig['name'])) {
        $jsonld['name'] = $websiteConfig['name'];
    }
    if (!empty($websiteConfig['url'])) {
        $jsonld['url'] = $websiteConfig['url'];
    }
    if (!empty($websiteConfig['description'])) {
        $jsonld['description'] = $websiteConfig['description'];
    }
    if (!empty($autoLanguageCode)) {
        $jsonld['inLanguage'] = $autoLanguageCode;
    }
    
    // Suchfunktion hinzufügen wenn aktiviert
    if (!empty($websiteConfig['potentialAction']['enabled']) && !empty($websiteConfig['potentialAction']['target'])) {
        $searchUrl = $websiteConfig['potentialAction']['target'];
        if (strpos($searchUrl, '{search_term_string}') !== false) {
            $jsonld['potentialAction'] = [
                '@type' => 'SearchAction',
                'target' => $searchUrl,
                'query-input' => 'required name=search_term_string'
            ];
        }
    }

    if (!empty($websiteConfig['custom_jsonld']) && is_array($websiteConfig['custom_jsonld'])) {
        $jsonld = CustomJsonLdHelper::mergeIntoSchema($jsonld, $websiteConfig['custom_jsonld']);
    }
    
    return $jsonld;
}

// JSON-LD Daten für die Vorschau generieren
$currentJsonLd = generateWebsiteJsonLd($websiteConfig, $autoLanguageCode);
$initialJsonOutput = $currentJsonLd ? json_encode($currentJsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '// Noch keine Konfiguration vorhanden\n// Füllen Sie das Formular aus, um eine JSON-LD Vorschau zu erhalten';
if (!is_string($initialJsonOutput)) {
    $initialJsonOutput = '// JSON-LD konnte nicht erstellt werden';
}

ob_start();

echo LanguageConfig::renderClangTabs($activeClangId);

echo '<style nonce="' . Response::getNonce() . '">
.jsonld-preview-col {
    position: relative;
}
.jsonld-preview-sticky {
    position: -webkit-sticky;
    position: sticky;
    top: 20px;
    box-sizing: border-box;
    max-height: calc(100vh - 40px);
    overflow-y: auto;
    overflow-x: hidden;
    overscroll-behavior: contain;
    padding-right: 8px;
}
#json-preview {
    min-height: 260px !important;
    max-height: calc(100vh - 170px);
    overflow: auto !important;
    margin-bottom: 12px;
}
</style>';

echo '' . Ui::scriptTag() . '
function updateWebsitePreview() {
    const name = document.getElementById("website_name")?.value || "";
    const url = document.getElementById("website_url")?.value || "";
    const description = document.getElementById("website_description")?.value || "";
    const inLanguage = ' . json_encode($autoLanguageCode, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ';
    const searchEnabled = !!document.querySelector("input[name=search_enabled]:checked");
    const searchUrl = document.getElementById("search_url")?.value || "";
    const customRaw = document.getElementById("website_custom_jsonld_raw")?.value || "";

    const jsonld = {
        "@context": "https://schema.org",
        "@type": "WebSite"
    };

    if (name) jsonld.name = name;
    if (url) jsonld.url = url;
    if (description) jsonld.description = description;
    if (inLanguage) jsonld.inLanguage = inLanguage;

    const searchHelp = document.getElementById("search_url_help");
    let searchValid = true;
    let searchHint = "Verwende {search_term_string} als Platzhalter.";

    if (searchEnabled) {
        if (!searchUrl.trim()) {
            searchValid = false;
            searchHint = "Bitte Such-URL eintragen, wenn die Suchfunktion aktiv ist.";
        } else if (searchUrl.indexOf("{search_term_string}") === -1) {
            searchValid = false;
            searchHint = "Die Such-URL muss den Platzhalter {search_term_string} enthalten.";
        }
    }

    if (searchHelp) {
        searchHelp.textContent = searchHint;
        searchHelp.style.color = searchValid ? "#999" : "#d9534f";
    }

    if (searchEnabled && searchValid && searchUrl) {
        jsonld.potentialAction = {
            "@type": "SearchAction",
            "target": searchUrl,
            "query-input": "required name=search_term_string"
        };
    }

    const customHelp = document.getElementById("website_custom_jsonld_help");
    if (customHelp) {
        customHelp.style.color = "#999";
        customHelp.textContent = "Nur JSON-Objekt, z. B. {\"keywords\": [\"jsonld\", \"seo\"]}. @context/@type/@id werden ignoriert.";
    }

    if (customRaw.trim()) {
        try {
            const customData = JSON.parse(customRaw);
            if (!customData || Array.isArray(customData) || typeof customData !== "object") {
                throw new Error("Custom JSON muss ein Objekt sein");
            }

            mergeCustomIntoSchema(jsonld, customData);
        } catch (error) {
            if (customHelp) {
                customHelp.style.color = "#d9534f";
                customHelp.textContent = "Ungueltiges Custom-JSON: " + (error && error.message ? error.message : "Bitte JSON pruefen.");
            }
        }
    }

    const preview = document.getElementById("json-preview");
    if (preview) {
        preview.textContent = JSON.stringify(jsonld, null, 2);
    }
}

function mergeCustomIntoSchema(target, source) {
    Object.keys(source || {}).forEach(function(key) {
        if (!key || key === "@context" || key === "@type" || key === "@id") {
            return;
        }

        const value = source[key];
        if (
            value && typeof value === "object" && !Array.isArray(value)
            && target[key] && typeof target[key] === "object" && !Array.isArray(target[key])
        ) {
            mergeCustomIntoSchema(target[key], value);
            return;
        }

        target[key] = value;
    });
}

function initPreviewFloating() {
    const previewCol = document.querySelector(".jsonld-preview-col");
    const previewSticky = document.querySelector(".jsonld-preview-sticky");
    if (!previewCol || !previewSticky) return;

    const row = previewCol.parentElement;
    const topOffset = 20;
    const placeholder = document.createElement("div");
    placeholder.style.display = "none";
    previewSticky.parentNode.insertBefore(placeholder, previewSticky);

    function resetPreviewPosition() {
        placeholder.style.display = "none";
        previewSticky.style.position = "";
        previewSticky.style.top = "";
        previewSticky.style.left = "";
        previewSticky.style.width = "";
        previewSticky.style.right = "";
    }

    function updateFloatingPreview() {
        const isDesktop = window.innerWidth >= 992;
        if (!isDesktop || !row) {
            resetPreviewPosition();
            return;
        }

        const rowRect = row.getBoundingClientRect();
        const colRect = previewCol.getBoundingClientRect();
        const colStyle = window.getComputedStyle(previewCol);
        const padLeft = parseFloat(colStyle.paddingLeft || "0") || 0;
        const padRight = parseFloat(colStyle.paddingRight || "0") || 0;
        const stickyHeight = previewSticky.offsetHeight;
        const shouldFloat = rowRect.top <= topOffset && rowRect.bottom > (topOffset + stickyHeight);

        if (shouldFloat) {
            placeholder.style.display = "block";
            placeholder.style.height = stickyHeight + "px";
            previewSticky.style.position = "fixed";
            previewSticky.style.top = topOffset + "px";
            previewSticky.style.left = (colRect.left + padLeft) + "px";
            previewSticky.style.width = Math.max(0, colRect.width - padLeft - padRight) + "px";
            previewSticky.style.right = "auto";
        } else {
            resetPreviewPosition();
        }
    }

    window.addEventListener("scroll", updateFloatingPreview);
    window.addEventListener("resize", updateFloatingPreview);
    updateFloatingPreview();
}

document.addEventListener("DOMContentLoaded", function() {
    const form = document.getElementById("website-main-form");
    if (form) {
        form.addEventListener("input", updateWebsitePreview);
        form.addEventListener("change", updateWebsitePreview);
    }

    updateWebsitePreview();
    initPreviewFloating();
});
</script>';

echo '<div class="row">';
echo '  <div class="col-md-6">';

echo '    <form method="post" id="website-main-form">';
echo          $csrfTokenField;
echo '      <input type="hidden" name="website_action" value="save">';
echo '      <input type="hidden" name="domain_id" value="' . $activeDomainId . '">';

echo '      <div class="panel panel-primary">';
echo '        <header class="panel-heading"><h1 class="panel-title">Grunddaten</h1></header>';
echo '        <div class="panel-body">';

echo '          <div class="form-group">';
echo '            <label for="website_name">Website-Name:</label>';
echo '            <input type="text" name="website_name" id="website_name" class="form-control" value="' . htmlspecialchars($websiteConfig['name'] ?? '') . '" placeholder="Meine Website" required>';
echo '          </div>';

echo '          <div class="form-group">';
echo '            <label for="website_url">Website-URL:</label>';
echo '            <input type="url" name="website_url" id="website_url" class="form-control" value="' . htmlspecialchars($websiteConfig['url'] ?? getWebsiteUrlForDomain($activeDomainId)) . '" placeholder="https://example.com" required>';
echo '          </div>';

echo '          <div class="form-group">';
echo '            <label for="website_description">Beschreibung:</label>';
echo '            <textarea name="website_description" id="website_description" class="form-control" rows="3" placeholder="Kurze Beschreibung der Website">' . htmlspecialchars($websiteConfig['description'] ?? '') . '</textarea>';
echo '          </div>';

echo '          <div class="form-group">';
echo '            <label for="breadcrumb_home_name">Breadcrumb: Bezeichnung der Startseite:</label>';
echo '            <input type="text" name="breadcrumb_home_name" id="breadcrumb_home_name" class="form-control" value="' . htmlspecialchars((string) ($websiteConfig['breadcrumb_home_name'] ?? '')) . '" placeholder="' . htmlspecialchars(JsonLdGenerator::getDefaultBreadcrumbHomeName($activeClangId)) . '">';
echo '            <small class="jsonld-x26 help-block">Optional, je Sprache. Leer lassen = Standard („Startseite“ bei Deutsch, „Home“ bei allen anderen Sprachen, wie im Platzhalter angezeigt).</small>';
echo '          </div>';

echo '          <div class="form-group">';
echo '            <label>Sprache:</label>';
echo '            <input type="text" class="form-control" value="' . htmlspecialchars($autoLanguageCode) . '" readonly>';
echo '            <small class="jsonld-x26 help-block">Wird automatisch aus der aktuellen REDAXO-Sprache gesetzt.</small>';
echo '          </div>';
echo '        </div>';
echo '      </div>';

echo '      <div class="panel panel-primary">';
echo '        <header class="panel-heading"><h1 class="panel-title">Suchfunktion</h1></header>';
echo '        <div class="panel-body">';

echo '          <div class="form-group">';
echo '            <label>';
echo '              <input type="checkbox" name="search_enabled" value="1"' . (($websiteConfig['potentialAction']['enabled'] ?? 0) ? ' checked' : '') . '> Website hat eine Suchfunktion';
echo '            </label>';
echo '          </div>';

echo '          <div class="form-group">';
echo '            <label for="search_url">Such-URL:</label>';
echo '            <input type="text" name="search_url" id="search_url" class="form-control" value="' . htmlspecialchars($websiteConfig['potentialAction']['target'] ?? '') . '" placeholder="https://example.com/search?q={search_term_string}">';
echo '            <small id="search_url_help" class="jsonld-x26 help-block">Verwende {search_term_string} als Platzhalter. Ohne aktivierte Suchfunktion wird kein SearchAction ausgegeben.</small>';
echo '          </div>';

echo '        </div>';
echo '      </div>';

echo '      <div class="panel panel-primary">';
echo '        <header class="panel-heading"><h1 class="panel-title">Custom JSON-LD Angaben</h1></header>';
echo '        <div class="panel-body">';

echo '          <div class="form-group">';
echo '            <label for="website_custom_jsonld_raw">Zusatzfelder (JSON-Objekt):</label>';
echo '            <textarea name="website_custom_jsonld_raw" id="website_custom_jsonld_raw" class="form-control" rows="8" placeholder="{&#10;  &quot;keywords&quot;: [&quot;jsonld&quot;, &quot;seo&quot;],&#10;  &quot;additionalType&quot;: &quot;https://example.com/types/custom&quot;&#10;}">' . htmlspecialchars($websiteConfig['custom_jsonld_raw'] ?? '') . '</textarea>';
echo '            <small id="website_custom_jsonld_help" class="jsonld-x26 help-block">Nur JSON-Objekt, z. B. {"keywords": ["jsonld", "seo"]}. @context/@type/@id werden ignoriert.</small>';
echo '          </div>';

echo '        </div>';
echo '      </div>';
echo '    </form>';

echo '  </div>';
echo '  <div class="col-md-6 jsonld-preview-col">';
echo '    <div class="jsonld-preview-sticky">';
echo '      <pre class="jsonld-x35" id="json-preview">' . htmlspecialchars($initialJsonOutput) . '</pre>';
echo '    </div>';
echo '  </div>';
echo '</div>';

echo '<style nonce="' . Response::getNonce() . '">';
echo '#jsonld-manager .rex-form-panel-footer {';
echo '    padding: 12px !important;';
echo '    background: rgba(0, 0, 0, .28) !important;';
echo '    border-top: 1px solid rgba(255, 255, 255, .08) !important;';
echo '    display: flex !important;';
echo '    justify-content: flex-end !important;';
echo '    align-items: center !important;';
echo '}';
echo '#jsonld-manager .rex-form-panel-footer .btn-toolbar {';
echo '    margin: 0 !important;';
echo '    width: auto !important;';
echo '    float: none !important;';
echo '}';
echo '#jsonld-manager .rex-form-panel-footer .btn {';
echo '    font-size: 14px;';
echo '    line-height: 1.3;';
echo '    padding-top: 7px;';
echo '    padding-bottom: 7px;';
echo '    float: none !important;';
echo '}';
echo '</style>';

echo '<div id="jsonld-manager">';
echo '<div class="rex-form-panel-footer">';
echo '  <div class="btn-toolbar">';
echo '    <button type="submit" form="website-main-form" name="website_save" class="btn btn-apply" value="1">Speichern</button>';
echo '  </div>';
echo '</div>';
echo '</div>';

$content = ob_get_clean();

echo Ui::section('WebSite Schema', $content);
