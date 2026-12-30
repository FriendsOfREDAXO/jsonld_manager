<?php

use Redaxo\Core\Config;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Http\Response;
use Redaxo\Core\Security\CsrfToken;
use Redaxo\Core\View\Message;
use Yakamara\YRewrite\YRewrite;
/**
 * JSON-LD Manager - llms.txt
 *
 * Domain- und sprachabhängige Verwaltung des llms.txt-Inhalts.
 */

use FriendsOfRedaxo\JsonLdManager\DomainConfig;
use FriendsOfRedaxo\JsonLdManager\LanguageConfig;
use FriendsOfRedaxo\JsonLdManager\LlmsTxt;

$csrfToken = CsrfToken::factory('jsonld_manager_llms_txt');
$csrfTokenField = $csrfToken->getHiddenField();
$func = Request::request('func', 'string', '');

$activeDomainId = DomainConfig::getActiveDomainId();
$supportedClangIds = LlmsTxt::getSupportedClangIds($activeDomainId);
$activeClangId = LanguageConfig::getActiveClangId($supportedClangIds);
$publicPath = LlmsTxt::getPublicPath($activeDomainId, $activeClangId);
$message = '';
$maxLength = 50000;
$maxUploadBytes = 100000;
$llmsContentOverride = null;
$allowedUploadExtensions = ['txt', 'md'];
$allowedUploadMimeTypes = ['text/plain', 'text/markdown', 'text/x-markdown', 'inode/x-empty'];
$initialTemplateShownConfigKey = LlmsTxt::getInitialTemplateShownKey($activeDomainId, $activeClangId);

if (!function_exists('jsonld_manager_llms_default_template')) {
    function jsonld_manager_llms_default_template(): string
    {
        return implode("\n", [
            '# llms.txt',
            '',
            '## Projektüberblick',
            '- Kurzbeschreibung der Website',
            '- Zielgruppen und Hauptnutzen',
            '',
            '## Inhalte und Prioritäten',
            '- Wichtigste Themenbereiche',
            '- Relevante Produkt-/Leistungsgruppen',
            '- Begriffe, die bevorzugt genutzt werden sollen',
            '',
            '## Qualitätsregeln',
            '- Antworten klar, präzise und faktenbasiert formulieren',
            '- Keine unbelegten Behauptungen',
            '- Bei Unsicherheit transparent auf fehlende Daten hinweisen',
            '',
            '## Kontakt und nächste Schritte',
            '- Gewünschte Handlungsoptionen für Nutzer',
            '- Relevante Kontaktkanäle',
            '',
            '## Ausschlüsse',
            '- Themen, die nicht beantwortet werden sollen',
            '- Rechtliche oder medizinische Beratung ausschließen (falls zutreffend)',
            '',
            '## Stand',
            '- Letzte Aktualisierung: ' . date('d.m.Y'),
        ]) . "\n";
    }
}

if (!function_exists('jsonld_manager_llms_format_warning')) {
    function jsonld_manager_llms_format_warning(string $warning): string
    {
        // Der Sprachhinweis ist fester, eigener HTML-Text (fett); alles andere wird escaped.
        if (str_starts_with($warning, '<strong>Hinweis: Geprüft wurde nur')) {
            // Zusätzlicher Umbruch über und unter dem Hinweis (zusammen mit dem <br> des implode = Leerzeile).
            return '<br>' . $warning . '<br>';
        }
        return htmlspecialchars($warning);
    }
}

if (!function_exists('jsonld_manager_llms_validate')) {
    /**
     * @return array{errors: array<int, string>, warnings: array<int, string>}
     */
    function jsonld_manager_llms_validate(string $content, int $maxLength): array
    {
        $errors = [];
        $warnings = [];

        if (mb_strlen($content) > $maxLength) {
            $errors[] = 'Der Inhalt ist zu lang. Erlaubt sind maximal ' . $maxLength . ' Zeichen.';
        }

        if (!preg_match('/^#\s+.+/m', $content)) {
            $warnings[] = 'Es wurde keine Hauptüberschrift gefunden (Zeile mit # Titel).';
        }

        if (!preg_match('/^##\s+.+/m', $content)) {
            $warnings[] = 'Es wurden keine Abschnittsüberschriften gefunden (Zeilen mit ## Titel).';
        }

        $sectionChecks = [
            'Projektüberblick' => '/^##\s+projektüberblick\b/mi',
            'Inhalte und Prioritäten' => '/^##\s+inhalte\s+und\s+prioritäten\b/mi',
            'Qualitätsregeln' => '/^##\s+qualitätsregeln\b/mi',
            'Kontakt und nächste Schritte' => '/^##\s+kontakt\s+und\s+nächste\s+schritte\b/mi',
            'Ausschlüsse' => '/^##\s+ausschlüsse\b/mi',
        ];

        $sectionWarnings = [];
        foreach ($sectionChecks as $label => $pattern) {
            if (!preg_match($pattern, $content)) {
                $sectionWarnings[] = 'Empfohlener Abschnitt fehlt: ' . $label . '.';
            }
        }
        if ($sectionWarnings !== []) {
            // Die Abschnittsprüfung kennt nur deutsche Überschriften.
            $warnings[] = '<strong>Hinweis: Geprüft wurde nur gegen die deutsche Version. Wurde die llms.txt in einer anderen Sprache verfasst, bitte die folgenden Hinweise zu fehlenden Abschnitten ignorieren.</strong>';
            $warnings = array_merge($warnings, $sectionWarnings);
        }

        $lines = preg_split('/\r\n|\r|\n/', $content);
        if (is_array($lines)) {
            foreach ($lines as $idx => $line) {
                if (mb_strlen($line) > 220) {
                    $warnings[] = 'Sehr lange Zeile erkannt (Zeile ' . ((int) $idx + 1) . ', über 220 Zeichen).';
                    break;
                }
            }
        }

        if (trim($content) === '') {
            $warnings[] = 'Die Datei ist aktuell leer.';
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }
}

if (!function_exists('jsonld_manager_llms_detect_executable_code')) {
    /**
     * @return array<int, string>
     */
    function jsonld_manager_llms_detect_executable_code(string $content): array
    {
        $matches = [];

        // Binär- oder Steuerzeichen (außer erlaubten Whitespace-Steuerzeichen) blockieren.
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $content)) {
            $matches[] = 'Die Datei enthält unzulässige Steuerzeichen/Binärdaten.';
        }

        $blockedPatterns = [
            '/<\?(php|=)?/i' => 'PHP-Tags sind nicht erlaubt.',
            '/<script\b/i' => 'Script-Tags sind nicht erlaubt.',
            '/^\s*#!.+$/m' => 'Shebang-Zeilen sind nicht erlaubt.',
            '/```[\s\S]*?```/m' => 'Codeblöcke mit ``` sind nicht erlaubt.',
            '/\b(?:eval|exec|shell_exec|passthru|system|proc_open|popen)\s*\(/i' => 'Ausführungsfunktionen sind nicht erlaubt.',
            '/\b(?:javascript:|vbscript:|powershell|cmd\.exe|bash\s+-c|sh\s+-c)\b/i' => 'Skriptausführung ist nicht erlaubt.',
        ];

        foreach ($blockedPatterns as $pattern => $errorMessage) {
            if (preg_match($pattern, $content)) {
                $matches[] = $errorMessage;
            }
        }

        return $matches;
    }
}

if ($func === 'download_llms_txt') {
    if (!$csrfToken->isValid()) {
        $message .= Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden.');
    } else {
        $downloadContent = LlmsTxt::getContent($activeDomainId, $activeClangId);
        if (trim($downloadContent) === '') {
            $downloadContent = jsonld_manager_llms_default_template();
        }

        Response::cleanOutputBuffers();
        Response::sendResource($downloadContent, 'text/plain; charset=UTF-8', contentDisposition: 'attachment', filename: 'llms.txt');
        exit;
    }
}

if ($func === 'save_llms_txt') {
    if (!$csrfToken->isValid()) {
        $message .= Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden.');
    } else {
        $llmsContent = Request::post('llms_txt_content', 'string', '');

        if (trim($llmsContent) === '') {
            try {
                LlmsTxt::deleteContent($activeDomainId, $activeClangId);
                Config::set('jsonld_manager', $initialTemplateShownConfigKey, true);
                $message .= Message::success('Leerer Inhalt gespeichert. ' . htmlspecialchars($publicPath) . ' antwortet für diese Domain und Sprache mit HTTP 404.');
            } catch (Throwable $e) {
                $message .= Message::error('llms.txt-Inhalt konnte nicht geleert werden: ' . htmlspecialchars($e->getMessage()));
            }

            $llmsContentOverride = '';
        } else {
            $validation = jsonld_manager_llms_validate($llmsContent, $maxLength);
            if (!empty($validation['errors'])) {
                $message .= Message::error(implode('<br>', array_map('htmlspecialchars', $validation['errors'])));
            } else {
                try {
                    LlmsTxt::setContent($activeDomainId, $activeClangId, $llmsContent);
                    Config::set('jsonld_manager', $initialTemplateShownConfigKey, true);
                    $message .= Message::success('llms.txt wurde erfolgreich gespeichert.');
                } catch (Throwable $e) {
                    $message .= Message::error('llms.txt konnte nicht gespeichert werden: ' . htmlspecialchars($e->getMessage()));
                }

                if (!empty($validation['warnings'])) {
                    $message .= Message::warning(implode('<br>', array_map('jsonld_manager_llms_format_warning', $validation['warnings'])));
                }
            }
        }
    }
} elseif ($func === 'import_llms_txt') {
    if (!$csrfToken->isValid()) {
        $message .= Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden.');
    } else {
        $upload = $_FILES['llms_txt_upload'] ?? null;

        if (!is_array($upload) || !array_key_exists('error', $upload)) {
            $message .= Message::warning('Bitte wähle zuerst eine Datei für den Import aus.');
        } elseif ((int) $upload['error'] !== UPLOAD_ERR_OK) {
            $message .= Message::error('Datei-Upload fehlgeschlagen. Bitte erneut versuchen.');
        } elseif (!isset($upload['size']) || (int) $upload['size'] > $maxUploadBytes) {
            $message .= Message::error('Die Import-Datei ist zu groß. Erlaubt sind maximal ' . $maxUploadBytes . ' Bytes.');
        } elseif (!isset($upload['tmp_name']) || !is_uploaded_file((string) $upload['tmp_name'])) {
            $message .= Message::error('Ungültiger Upload erkannt.');
        } elseif (!isset($upload['name']) || !is_string($upload['name'])) {
            $message .= Message::error('Dateiname fehlt oder ist ungültig.');
        } else {
            $canImport = true;
            $extension = strtolower((string) pathinfo((string) $upload['name'], PATHINFO_EXTENSION));
            if (!in_array($extension, $allowedUploadExtensions, true)) {
                $message .= Message::error('Nur Dateien mit den Endungen .txt oder .md sind erlaubt.');
                $canImport = false;
            } else {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeType = $finfo ? (string) finfo_file($finfo, (string) $upload['tmp_name']) : '';
                if ($finfo) {
                    finfo_close($finfo);
                }

                if ($mimeType !== '' && !in_array($mimeType, $allowedUploadMimeTypes, true)) {
                    $message .= Message::error('Ungültiger Dateityp erkannt (' . htmlspecialchars($mimeType) . '). Erlaubt sind nur reine Textdateien (.txt/.md).');
                    $canImport = false;
                }
            }

            if (!$canImport) {
                $llmsContentOverride = LlmsTxt::getContent($activeDomainId, $activeClangId);
            } else {
                $importContentRaw = file_get_contents((string) $upload['tmp_name']);
                if ($importContentRaw === false) {
                    $message .= Message::error('Die Upload-Datei konnte nicht gelesen werden.');
                } else {
                    $importContent = preg_replace('/^\xEF\xBB\xBF/', '', (string) $importContentRaw);
                    $securityIssues = jsonld_manager_llms_detect_executable_code((string) $importContent);

                    if (!empty($securityIssues)) {
                        $message .= Message::error(implode('<br>', array_map('htmlspecialchars', $securityIssues)));
                    } else {
                        $validation = jsonld_manager_llms_validate((string) $importContent, $maxLength);

                        if (!empty($validation['errors'])) {
                            $message .= Message::error(implode('<br>', array_map('htmlspecialchars', $validation['errors'])));
                        } else {
                            try {
                                LlmsTxt::setContent($activeDomainId, $activeClangId, (string) $importContent);
                                Config::set('jsonld_manager', $initialTemplateShownConfigKey, true);
                                $message .= Message::success('llms.txt wurde aus der Upload-Datei importiert.');
                            } catch (Throwable $e) {
                                $message .= Message::error('Import fehlgeschlagen: ' . htmlspecialchars($e->getMessage()));
                            }

                            if (!empty($validation['warnings'])) {
                                $message .= Message::warning(implode('<br>', array_map('jsonld_manager_llms_format_warning', $validation['warnings'])));
                            }
                        }
                    }
                }
            }
        }
    }
} elseif ($func === 'load_llms_template') {
    if (!$csrfToken->isValid()) {
        $message .= Message::error('Sicherheitsprüfung fehlgeschlagen (CSRF). Bitte Seite neu laden.');
    } else {
        $llmsContentOverride = jsonld_manager_llms_default_template();
        Config::set('jsonld_manager', $initialTemplateShownConfigKey, true);
        $message .= Message::success('Grundstruktur wurde in den Editor geladen. Zum Übernehmen bitte speichern.');
    }
}

$llmsContent = LlmsTxt::getContent($activeDomainId, $activeClangId);

if (is_string($llmsContentOverride)) {
    $llmsContent = $llmsContentOverride;
} elseif (trim($llmsContent) === '' && !((bool) Config::get('jsonld_manager', $initialTemplateShownConfigKey, false))) {
    $llmsContent = jsonld_manager_llms_default_template();
}

ob_start();
?>

<?= $message ?>

<?= LanguageConfig::renderClangTabs($activeClangId, $supportedClangIds) ?>

<form method="post" action="" id="jsonld-llms-txt-form" enctype="multipart/form-data">
    <div class="jsonld-cols">
        <div class="jsonld-col-7">
            <input type="hidden" name="func" value="save_llms_txt">
            <input type="hidden" name="domain_id" value="<?= $activeDomainId ?>">
            <input type="hidden" name="clang_id" value="<?= $activeClangId ?>">
            <?= $csrfTokenField ?>

            <div class="rex-section">
                <header class="rex-section-header">
                    <h2 class="rex-section-title">llms.txt</h2>
                </header>
                <div class="rex-section-body">
                    <p class="jsonld-gap rex-field-note">
                        Der Inhalt wird für die aktive Domain und Sprache gespeichert und dort dynamisch unter <code><?= htmlspecialchars($publicPath) ?></code> ausgeliefert.
                    </p>
                    <p class="jsonld-gap rex-field-note">
                        Zeichen: <?= mb_strlen($llmsContent) ?> / <?= $maxLength ?>
                    </p>
                    <textarea
                        name="llms_txt_content"
                        aria-label="Inhalt der llms.txt"
                        class="jsonld-code jsonld-code-tall rex-input"
                        rows="28"
                       
                        placeholder="# llms.txt&#10;&#10;## Über dieses Projekt&#10;Kurze, klare Beschreibung für KI-Systeme ..."><?= htmlspecialchars($llmsContent) ?></textarea>
                </div>
            </div>
        </div>

        <div class="jsonld-col-5">
            <div class="rex-section">
                <header class="rex-section-header">
                    <h2 class="rex-section-title">Hinweise zu Inhalt, Tipps und Datei-Verhalten</h2>
                </header>
                <div class="rex-section-body">
                    <p>
                        <strong>Ziel:</strong> KI-Systemen eine knappe, klare Orientierung zu Inhalt,
                        Tonalität und Grenzen der Website geben.
                    </p>
                    <hr>
                    <p>
                        <strong>Speichern und Löschen:</strong><br>
                        Beim Speichern wird nur der Inhalt der aktiven Domain und Sprache geändert.
                        Ein leer gespeicherter Inhalt führt für diese Sprach-URL zu HTTP 404.
                        Inhalte anderer Domains und Sprachen bleiben unverändert.
                    </p>
                    <hr>
                    <p><strong>Empfohlene Abschnitte:</strong></p>
                    <ul>
                        <li><strong>Projektüberblick:</strong> Was ist die Website, für wen ist sie?</li>
                        <li><strong>Inhaltsbereiche:</strong> Welche Themen sind wichtig, welche nicht?</li>
                        <li><strong>Qualitätsregeln:</strong> Sprache, Faktenlage, Aktualität, Quellen.</li>
                        <li><strong>Kontakt & Aktionen:</strong> Gewünschte nächste Schritte für Nutzer.</li>
                        <li><strong>Ausschlüsse:</strong> Was nicht geraten oder automatisiert werden soll.</li>
                    </ul>
                    <hr>
                    <p>
                        <strong>Tipps:</strong><br>
                        Kurze Sätze, klare Überschriften, keine Marketing-Floskeln. Lieber konkret als lang.
                        <a href="https://www.markdownguide.org/basic-syntax/" target="_blank" rel="noopener noreferrer">Markdown</a> ist erlaubt und für Struktur empfohlen.
                    </p>
                    <p>
                        <strong>Mehrsprachigkeit:</strong><br>
                        Die Startsprache einer YRewrite-Domain wird unter <code>/llms.txt</code> ausgeliefert. Weitere aktive Sprachen folgen ihrem von YRewrite erzeugten Sprachpfad.
                        Fehlt ausnahmsweise ein YRewrite-Sprachpfad, wird <code>/llms_{sprachcode}.txt</code> verwendet.
                        Sprachcodes und Pfade werden automatisch ermittelt; es gibt keinen inhaltlichen Fallback auf eine andere Sprache.
                    </p>
                    <hr>
                    <p>
                        <strong>Debug-Integration:</strong><br>
                        Bei aktiviertem JSON-LD-Debug-Modus wird der Inhalt der aktuellen Domain und Sprache
                        zusätzlich im Frontend-Debug-Fenster als eigener Eintrag angezeigt.
                    </p>
                </div>
            </div>

            <div class="rex-section">
                <header class="rex-section-header">
                    <h2 class="rex-section-title">Grundstruktur | Import / Export</h2>
                </header>
                <div class="rex-section-body">
                    <p class="rex-field-note">
                        Du kannst die Grundstruktur in den Editor laden, den Inhalt als Datei herunterladen
                        oder eine vorhandene <code>llms.txt</code>/<code>.md</code>-Datei importieren.
                    </p>
                    <p class="rex-field-note">
                        Grundstruktur, Import und Export beziehen sich ausschließlich auf die aktuell gewählte Domain und Sprache.
                    </p>
                    <p class="rex-field-note">
                        Sicherheitsregeln: nur <code>.txt</code> und <code>.md</code>, keine Skript-/Code-Inhalte,
                        keine ausführbaren Codeblöcke.
                    </p>
                    <div class="rex-field">
                        <label class="rex-field-label" for="llms_txt_upload">Datei importieren</label>
                        <input type="file" id="llms_txt_upload" name="llms_txt_upload" class="rex-input" accept=".txt,.md,text/plain,text/markdown">
                        <small class="rex-field-note">Maximal <?= $maxUploadBytes ?> Bytes.</small>
                    </div>
                    <div class="jsonld-inline">
                        <button type="submit" class="rex-button" name="func" value="load_llms_template" form="jsonld-llms-txt-form">Grundstruktur laden</button>
                        <button type="submit" class="rex-button" name="func" value="import_llms_txt" form="jsonld-llms-txt-form">Datei importieren</button>
                        <button type="submit" class="rex-button" name="func" value="download_llms_txt" form="jsonld-llms-txt-form">Als Datei herunterladen</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="rex-section rex-section-footer jsonld-footer">
        <button type="submit" class="rex-button" data-variant="primary" name="func" value="save_llms_txt" form="jsonld-llms-txt-form">Speichern</button>
    </div>
</form>

<?php
$content = ob_get_clean();
echo $content;
