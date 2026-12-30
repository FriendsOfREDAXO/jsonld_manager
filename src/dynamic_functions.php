<?php

namespace FriendsOfRedaxo\JsonLdManager {

use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Core;
use Redaxo\Core\Database\Sql;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Language\Language;
use Yakamara\YRewrite\YRewrite;

/**
 * Dynamisches JSON-LD für URL-Profile generieren.
 *
 * @deprecated Wird von der automatischen Ausgabe (boot.php) nicht mehr genutzt.
 * Das Schema für dynamische URL-Profile erzeugt jetzt ausschließlich
 * JsonLdGenerator::generateDynamicSchema() als Teil des @graph, damit es nicht
 * doppelt im <head> landet und Frontend/Backend-Vorschau übereinstimmen.
 * Die Funktion bleibt für manuelle Einbindung im Template erhalten.
 *
 * @param int|string $profileId ID des URL-Profils
 * @param int|string $dataId ID des Datensatzes
 * @return string JSON-LD Script oder leer
 */
function generateDynamicJsonLd(int|string $profileId, int|string $dataId): string {
    try {
        $profileId = (int) $profileId;
        $dataId = (int) $dataId;

        if ($profileId <= 0 || $dataId <= 0) {
            return '';
        }

        // URL-Profil laden
        $profile = Sql::factory()->getArray(
            'SELECT * FROM ' . Core::TABLE_PREFIX . 'url_generator_profile' . ' WHERE id = ?',
            [$profileId]
        );
        
        if (!$profile) {
            return '';
        }
        $profile = $profile[0];
        
        // Mapping für dieses Profil laden
        $mapping = Sql::factory()->getArray(
            'SELECT * FROM ' . Core::TABLE_PREFIX . 'jsonld_url_profile_mappings' . ' WHERE url_profile_id = ? AND active = 1',
            [$profileId]
        );
        
        if (!$mapping) {
            return '';
        }
        $mapping = $mapping[0];
        
        // Datensatz aus YForm-Tabelle laden
        $yformTableName = null;
        if (!empty($profile['table_parameters']) && is_string($profile['table_parameters'])) {
            $tableParams = json_decode($profile['table_parameters'], true);
            if ($tableParams && !empty($tableParams['table_name'])) {
                $tableName = $tableParams['table_name'];
                if (is_string($tableName)) {
                    $yformTableName = $tableName;
                }
            }
        }
        
        // Fallback: Korrigiere Tabellenname (entferne 1_xxx_ Prefix)
        if (!$yformTableName) {
            $tableName = $profile['table_name'] ?? '';
            $yformTableName = str_replace('1_xxx_', '', (string) $tableName);
        }

        if (!isValidTableName($yformTableName)) {
            return '';
        }
        
        // WICHTIG: YForm-Tabellenname bereits mit rex_ Prefix - nicht nochmal durch getTable() hinzufügen!
        $dataRow = Sql::factory()->getArray(
            'SELECT * FROM ' . $yformTableName . ' WHERE id = ?',
            [$dataId]
        );
        
        if (!$dataRow) {
            return '';
        }
        $dataRow = $dataRow[0];
        
        // Field-Mappings anwenden
        $fieldMappings = [];
        if (isset($mapping['field_mappings']) && is_string($mapping['field_mappings'])) {
            $fieldMappings = json_decode($mapping['field_mappings'], true) ?: [];
        }
        if (!$fieldMappings) {
            return '';
        }
        
        // Schema-Objekt erstellen
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => $mapping['schema_type']
        ];
        
        // Aktuelle URL als @id verwenden
        $requestPath = (string) Request::server('REQUEST_URI', 'string', '/');
        $requestPath = '/' . ltrim(parse_url($requestPath, PHP_URL_PATH) ?: '', '/');
        $baseUrl = DomainConfig::getBaseUrl();
        $schema['@id'] = rtrim($baseUrl, '/') . $requestPath;
        
        // URL-Property automatisch setzen falls im Mapping vorhanden
        if (isset($fieldMappings['url'])) {
            $schema['url'] = $schema['@id'];
        }
        
        // Flache Einzelwerte für strukturierte Mappings (Offer, PostalAddress, Öffnungszeiten, …) auflösen
        $resolveLeaf = static function (array $leaf) use ($dataRow): mixed {
            if ($leaf['type'] === 'static') {
                return $leaf['value'];
            }
            if ($leaf['type'] === 'field' && is_string($leaf['value']) && isset($dataRow[$leaf['value']])) {
                return $dataRow[$leaf['value']];
            }

            return null;
        };

        // Felder mappen - KORREKTE AUFLÖSUNG DER MAPPING-OBJEKTE
        foreach ($fieldMappings as $schemaProperty => $fieldMapping) {
            if (Mapping\DynamicFieldMapper::isStructuredMapping($fieldMapping)) {
                $structured = Mapping\DynamicFieldMapper::resolveStructured((string) $schemaProperty, $fieldMapping, $resolveLeaf);
                if ($structured !== null) {
                    $schema[$schemaProperty] = $structured;
                }
                continue;
            }

            if (is_array($fieldMapping)) {
                // Neues Mapping-Format: {"type":"field","value":"title"} oder {"type":"static","value":"..."}
                if (isset($fieldMapping['type']) && isset($fieldMapping['value'])) {
                    if ($fieldMapping['type'] === 'field') {
                        // Feld aus Datensatz auflösen
                        $fieldName = $fieldMapping['value'];
                        if (isset($dataRow[$fieldName])) {
                            $value = $dataRow[$fieldName];
                            
                            // Spezial-Behandlung für Bilder
                            if (in_array($schemaProperty, ['image', 'photo']) && !empty($value)) {
                                if (Addon::exists('yrewrite') && class_exists(YRewrite::class)) {
                                    $schema[$schemaProperty] = YRewrite::getFullPath('media/' . $value);
                                } else {
                                    $schema[$schemaProperty] = Url::frontend('media/' . $value);
                                }
                            } else {
                                $schema[$schemaProperty] = $value;
                            }
                        }
                    } elseif ($fieldMapping['type'] === 'static') {
                        // Statischer Wert
                        $schema[$schemaProperty] = $fieldMapping['value'];
                    }
                } else {
                    // Altes Array-Format - als statischer Wert behandeln
                    $schema[$schemaProperty] = $fieldMapping;
                }
            } elseif (is_string($fieldMapping) && isset($dataRow[$fieldMapping])) {
                // Altes einfaches Feld-Mapping
                $value = $dataRow[$fieldMapping];
                
                // Spezial-Behandlung für Bilder
                if (in_array($schemaProperty, ['image', 'photo']) && !empty($value)) {
                    if (Addon::exists('yrewrite') && class_exists(YRewrite::class)) {
                        $schema[$schemaProperty] = YRewrite::getFullPath('media/' . $value);
                    } else {
                        $schema[$schemaProperty] = Url::frontend('media/' . $value);
                    }
                } else {
                    $schema[$schemaProperty] = $value;
                }
            } elseif (is_string($fieldMapping) && $fieldMapping !== '') {
                // Statischer String-Wert
                $schema[$schemaProperty] = $fieldMapping;
            }
        }
        
        $meta = [
            'article_id' => 0,
            'clang_id' => (int) Language::getCurrentId(),
            'branch_id' => null,
            'types' => [$mapping['schema_type']],
            'dynamic_profile_id' => (int) $profileId,
            'dynamic_data_id' => (int) $dataId
        ];

        $payload = JsonLdGenerator::buildPayload([$schema]);
        $json = JsonLdGenerator::encodePayload($payload);

        $html = '<script type="application/ld+json">' . "\n" . $json . "\n" . '</script>' . "\n";
        if (function_exists('jsonld_is_debug_enabled') && jsonld_is_debug_enabled() && function_exists('jsonld_render_debug_overlay_script')) {
            $html .= jsonld_render_debug_overlay_script($payload, $meta);
        }

        return $html;
        
    } catch (\Exception $e) {
        if (Core::isDevMode()) {
            return '<!-- JSON-LD Error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . ' -->' . "\n";
        }
        return '';
    }
}

function isValidTableName(?string $tableName): bool {
    return is_string($tableName) && preg_match('/^[A-Za-z0-9_]+$/', $tableName) === 1;
}
}

namespace {
    function generateDynamicJsonLd(int|string $profileId, int|string $dataId): string {
        return \FriendsOfRedaxo\JsonLdManager\generateDynamicJsonLd($profileId, $dataId);
    }
}
