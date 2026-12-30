<?php

use Redaxo\Core\Form\Widget\MediaInput;
use FriendsOfRedaxo\JsonLdManager\Ui;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\MediaPool\Media;
use Redaxo\Core\Security\CsrfToken;
use Redaxo\Core\View\Message;
/**
 * JSON-LD Manager - Person Schema
 */
use FriendsOfRedaxo\JsonLdManager\LanguageConfig;
use FriendsOfRedaxo\JsonLdManager\DomainConfig;
use FriendsOfRedaxo\JsonLdManager\CustomJsonLdHelper;

/**
 * Liste aus Eingabefeld parsen (Zeilen oder kommagetrennt).
 *
 * @param string $input
 * @return array<int, string>
 */
function jsonld_manager_parse_list_input(string $input): array
{
    $parts = preg_split('/[\r\n,]+/', $input) ?: [];
    $parts = array_values(array_filter(array_map('trim', $parts)));
    return array_values(array_unique($parts));
}

$personAction = Request::post('person_action', 'string', '');
$addon = Addon::require('jsonld_manager');
$activeClangId = LanguageConfig::getActiveClangId();
$activeDomainId = DomainConfig::getActiveDomainId();
$csrfToken = CsrfToken::factory('jsonld_manager_global_person');
$csrfTokenField = $csrfToken->getHiddenField();

// Website-URL basierend auf aktiver Domain ermitteln
function getWebsiteUrlForDomain(?int $domainId = null): string {
    if (DomainConfig::isMultiDomain() && $domainId) {
        $activeDomain = DomainConfig::getActiveDomain();
        if ($activeDomain && isset($activeDomain['domain'])) {
            $domain = (string) $activeDomain['domain'];
            if (strpos($domain, 'http') !== 0) {
                $protocol = (strpos($domain, 'local') !== false) ? 'http://' : 'https://';
                return rtrim($protocol . $domain, '/');
            }
            return rtrim($domain, '/');
        }
    }
    return Url::absoluteBase();
}

if ($personAction === 'save') {
    if (!$csrfToken->isValid()) {
        echo Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden.');
    } else {
    $sameAs = jsonld_manager_parse_list_input(Request::post('person_same_as', 'string', ''));

    $customRaw = Request::post('person_custom_jsonld_raw', 'string', '');
    $customParse = CustomJsonLdHelper::parseCustomObject($customRaw);

    if (!empty($customParse['errors'])) {
        echo Message::error(implode(' ', $customParse['errors']));
    } else {
    $config = [
        'name' => Request::post('person_name', 'string', ''),
        'jobTitle' => Request::post('person_job_title', 'string', ''),
        'url' => Request::post('person_url', 'string', ''),
        'image' => Request::post('person_image', 'string', ''),
        'sameAs' => $sameAs,
        'custom_jsonld_raw' => $customParse['raw'],
        'custom_jsonld' => $customParse['data'],
    ];

    // Domain + Sprach-spezifische Konfiguration speichern
    if (DomainConfig::isMultiDomain()) {
        $configKey = 'person_schema_domain_' . $activeDomainId . '_clang_' . $activeClangId;
        $addon->setConfig($configKey, $config);
    } else {
        LanguageConfig::setLocalizedConfig($addon, 'person_schema', $activeClangId, $config);
    }

    echo Message::success('Person Schema wurde gespeichert.');
    if (!empty($customParse['warnings'])) {
        echo Message::warning(implode('<br>', array_map('htmlspecialchars', $customParse['warnings'])));
    }
    }
    }
}

// Domain + Sprach-spezifische Konfiguration laden
if (DomainConfig::isMultiDomain()) {
    $configKey = 'person_schema_domain_' . $activeDomainId . '_clang_' . $activeClangId;
    $personConfig = $addon->getConfig($configKey, []);
    if (empty($personConfig)) {
        $personConfig = LanguageConfig::getLocalizedConfig($addon, 'person_schema', $activeClangId, []);
    }
} else {
    $personConfig = LanguageConfig::getLocalizedConfig($addon, 'person_schema', $activeClangId, []);
}

$mediaBaseUrl = rtrim(getWebsiteUrlForDomain($activeDomainId), '/') . '/media/';

ob_start();

echo LanguageConfig::renderClangTabs($activeClangId);

echo '' . Ui::scriptTag() . '
const personMediaBaseUrl = ' . json_encode($mediaBaseUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ';

function personImageToUrl(file) {
    const value = (file || "").trim();
    if (!value) {
        return "";
    }
    if (/^https?:\/\//i.test(value)) {
        return value;
    }
    return personMediaBaseUrl + encodeURIComponent(value).replace(/%2F/g, "/");
}

function updatePersonPreview() {
    const name = document.getElementById("person_name")?.value || "";
    const jobTitle = document.getElementById("person_job_title")?.value || "";
    const url = document.getElementById("person_url")?.value || "";
    const imageRaw = document.querySelector("input[name=person_image]") ? document.querySelector("input[name=person_image]").value : "";
    const sameAsRaw = document.getElementById("person_same_as")?.value || "";
    const customRaw = document.getElementById("person_custom_jsonld_raw")?.value || "";

    const sameAs = sameAsRaw.split(/[\n,]+/).map(function(v) { return v.trim(); }).filter(Boolean);

    const jsonld = {
        "@context": "https://schema.org",
        "@type": "Person"
    };

    if (name) jsonld.name = name;
    if (jobTitle) jsonld.jobTitle = jobTitle;
    if (url) jsonld.url = url;
    const imageUrl = personImageToUrl(imageRaw);
    if (imageUrl) jsonld.image = imageUrl;
    if (sameAs.length) jsonld.sameAs = sameAs;

    try {
        const custom = parseCustomJsonObject(customRaw);
        if (custom) {
            mergeCustomIntoSchema(jsonld, custom);
        }
        setCustomJsonHint("");
    } catch (err) {
        setCustomJsonHint(err.message || "Ungültiges Custom-JSON.");
    }

    const preview = document.getElementById("json-preview");
    if (preview) {
        preview.textContent = JSON.stringify(jsonld, null, 2);
    }
}

function parseCustomJsonObject(raw) {
    const value = (raw || "").trim();
    if (!value) {
        return null;
    }

    let parsed;
    try {
        parsed = JSON.parse(value);
    } catch (e) {
        throw new Error("Custom JSON ist ungültig.");
    }

    if (!parsed || Array.isArray(parsed) || typeof parsed !== "object") {
        throw new Error("Custom JSON muss ein Objekt sein.");
    }

    return parsed;
}

function mergeCustomIntoSchema(target, custom) {
    const protectedKeys = { "@context": true, "@type": true, "@id": true };

    Object.keys(custom).forEach(function(key) {
        if (protectedKeys[key]) {
            return;
        }

        const value = custom[key];
        if (
            value
            && typeof value === "object"
            && !Array.isArray(value)
            && target[key]
            && typeof target[key] === "object"
            && !Array.isArray(target[key])
        ) {
            mergeCustomIntoSchema(target[key], value);
            return;
        }

        target[key] = value;
    });
}

function setCustomJsonHint(message) {
    const help = document.getElementById("person_custom_jsonld_help");
    if (!help) {
        return;
    }

    if (message) {
        help.textContent = message;
        help.style.color = "var(--rex-color-danger-text)";
    } else {
        help.textContent = "Optionales JSON-Objekt mit Zusatzfeldern. @context, @type und @id werden ignoriert.";
        help.style.color = "";
    }
}

document.addEventListener("DOMContentLoaded", function() {
    const form = document.getElementById("person-main-form");
    if (form) {
        form.addEventListener("input", updatePersonPreview);
        form.addEventListener("change", updatePersonPreview);
    }

    updatePersonPreview();
});
</script>';

echo '<div class="jsonld-cols">';
echo '  <div class="jsonld-col-6">';

echo '    <form method="post" id="person-main-form">';
echo          $csrfTokenField;
echo '      <input type="hidden" name="person_action" value="save">';
echo '      <input type="hidden" name="domain_id" value="' . $activeDomainId . '">';

echo '      <div class="rex-section">';
echo '        <header class="rex-section-header"><h2 class="rex-section-title">Person</h2></header>';
echo '        <div class="rex-section-body">';

echo '          <div class="rex-field">';
echo '            <label class="rex-field-label" for="person_name">Name</label>';
echo '            <input type="text" name="person_name" id="person_name" class="rex-input" value="' . htmlspecialchars($personConfig['name'] ?? '') . '" placeholder="Max Mustermann" required>';
echo '          </div>';

echo '          <div class="rex-field">';
echo '            <label class="rex-field-label" for="person_job_title">Berufsbezeichnung (jobTitle)</label>';
echo '            <input type="text" name="person_job_title" id="person_job_title" class="rex-input" value="' . htmlspecialchars($personConfig['jobTitle'] ?? '') . '" placeholder="Bildender Künstler">';
echo '          </div>';

echo '          <div class="rex-field">';
echo '            <label class="rex-field-label" for="person_url">Website/URL</label>';
echo '            <input type="url" name="person_url" id="person_url" class="rex-input" value="' . htmlspecialchars($personConfig['url'] ?? getWebsiteUrlForDomain($activeDomainId)) . '" placeholder="https://example.at">';
echo '          </div>';

echo '        </div>';
echo '      </div>';

echo '      <div class="rex-section">';
echo '        <header class="rex-section-header"><h2 class="rex-section-title">Portrait/Bild</h2></header>';
echo '        <div class="rex-section-body">';

$personImageWidget = (string) new MediaInput(
    'person_image',
    'person_image',
    ((string) ($personConfig['image'] ?? '')) ?: null,
    types: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'],
    preview: true,
)->render();

echo '          <div class="rex-field">';
echo '            <label class="rex-field-label" for="person_image">Portrait</label>';
echo            $personImageWidget;
echo '            <small class="rex-field-note">Ausgabe in JSON-LD als <code>image</code> (absolute URL). Empfehlung: Quadrat oder Hochformat, mindestens 400×400.</small>';
echo '          </div>';

echo '        </div>';
echo '      </div>';

echo '      <div class="rex-section">';
echo '        <header class="rex-section-header"><h2 class="rex-section-title">Profile/Links (sameAs)</h2></header>';
echo '        <div class="rex-section-body">';

echo '          <div class="rex-field">';
echo '            <label class="rex-field-label" for="person_same_as">Profile/Links</label>';
echo '            <textarea name="person_same_as" id="person_same_as" class="rex-input" rows="4" placeholder="https://www.instagram.com/...&#10;https://www.wikidata.org/wiki/...">' . htmlspecialchars(implode("\n", (array) ($personConfig['sameAs'] ?? []))) . '</textarea>';
echo '            <small class="rex-field-note">Eine URL pro Zeile oder kommagetrennt (z. B. Social-Media, Wikidata).</small>';
echo '          </div>';

echo '        </div>';
echo '      </div>';

echo '      <div class="rex-section">';
echo '        <header class="rex-section-header"><h2 class="rex-section-title">Custom Angaben</h2></header>';
echo '        <div class="rex-section-body">';
echo '          <div class="rex-field">';
echo '            <label class="rex-field-label" for="person_custom_jsonld_raw">Zusätzliche JSON-LD Felder (JSON-Objekt)</label>';
echo '            <textarea name="person_custom_jsonld_raw" id="person_custom_jsonld_raw" class="rex-input" rows="10" placeholder="{&#10;  &quot;knowsAbout&quot;: [&quot;Malerei&quot;, &quot;zeitgenössische Kunst&quot;],&#10;  &quot;alumniOf&quot;: {&#10;    &quot;@type&quot;: &quot;EducationalOrganization&quot;,&#10;    &quot;name&quot;: &quot;Akademie der bildenden Künste Wien&quot;&#10;  }&#10;}">' . htmlspecialchars((string) ($personConfig['custom_jsonld_raw'] ?? '')) . '</textarea>';
echo '            <small id="person_custom_jsonld_help" class="rex-field-note">Optionales JSON-Objekt mit Zusatzfeldern (z. B. knowsAbout, alumniOf, memberOf, award, nationality). @context, @type und @id werden ignoriert.</small>';
echo '          </div>';
echo '        </div>';
echo '      </div>';
echo '    </form>';

echo '  </div>';
echo '  <div class="jsonld-col-6 jsonld-preview-col">';
echo '    <div class="jsonld-preview-sticky">';
echo '      <pre id="json-preview">Geben Sie Daten ein um eine Vorschau zu sehen...</pre>';
echo '    </div>';
echo '  </div>';
echo '</div>';

echo '<div id="jsonld-manager">';
echo '<div class="rex-section rex-section-footer jsonld-footer">';
echo '  <div>';
echo '    <button type="submit" form="person-main-form" name="person_save" class="rex-button" data-variant="primary" value="1">Speichern</button>';
echo '  </div>';
echo '</div>';
echo '</div>';

$content = ob_get_clean();

echo $content;
