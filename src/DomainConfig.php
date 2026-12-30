<?php

namespace FriendsOfRedaxo\JsonLdManager;

use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Core;
use Redaxo\Core\Database\Exception\SqlException;
use Redaxo\Core\Database\Sql;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Http\Session;
use Redaxo\Core\Language\Language;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\View\Component\SegmentedControl;
use Redaxo\Core\View\Component\SegmentedControlItem;
use Yakamara\YRewrite\YRewrite;


use function Redaxo\Core\View\escape;

class DomainConfig
{
    private const SESSION_KEY = 'jsonld_manager_active_domain_id';
    private const MAX_REDIRECT_CHAIN = 20;

    /** @return array<int, array<string, mixed>> */
    public static function getDomains(): array
    {
        // Prüfen ob YRewrite installiert und aktiv ist
        if (!Addon::exists('yrewrite')) {
            return [];
        }

        try {
            $sql = Sql::factory();
            $sql->setQuery('SELECT id, domain, mount_id, start_id, clang_start FROM ' . Core::TABLE_PREFIX . 'yrewrite_domain' . ' ORDER BY domain ASC');
            return $sql->getArray();
        } catch (SqlException $e) {
            // Fallback wenn Tabelle nicht existiert oder leer ist
            return [];
        }
    }

    public static function isMultiDomain(): bool
    {
        return count(self::getDomains()) > 1;
    }

    public static function getActiveDomainId(): int
    {
        // Auswahl per URL-Parameter nur im Backend, im Frontend zählt allein die aufgerufene Domain
        $requested = Core::isBackend() ? Request::request('domain_id', 'int', 0) : 0;
        if ($requested > 0 && self::domainExists($requested)) {
            Session::getAttributes()->set(self::SESSION_KEY, $requested);
            return $requested;
        }

        // Frontend: ohne Session arbeiten (verhindert Fehler bei nicht eingeloggten Besuchern)
        if (!Core::isBackend()) {
            $currentDomainId = self::getCurrentFrontendDomainId();
            if ($currentDomainId !== null) {
                return $currentDomainId;
            }
        } else {
            // Backend: Session-Auswahl berücksichtigen
            $sessionDomainId = (int) Session::getAttributes()->get(self::SESSION_KEY, 0);
            if ($sessionDomainId > 0 && self::domainExists($sessionDomainId)) {
                return $sessionDomainId;
            }
        }

        // Fallback zur ersten Domain
        $domains = self::getDomains();
        if (!empty($domains)) {
            $fallbackDomainId = (int) $domains[0]['id'];
            if (Core::isBackend()) {
                Session::getAttributes()->set(self::SESSION_KEY, $fallbackDomainId);
            }
            return $fallbackDomainId;
        }

        return 1; // Notfall-Fallback
    }

    /**
     * Liefert die aktuelle Frontend-Domain ohne Fallback auf eine andere
     * konfigurierte YRewrite-Domain.
     */
    public static function getCurrentFrontendDomainId(): ?int
    {
        $domains = self::getDomains();
        if (!Addon::exists('yrewrite') || $domains === []) {
            return 1;
        }

        if (Core::isBackend() || !class_exists(YRewrite::class)) {
            return null;
        }

        $currentDomain = self::getCurrentFrontendDomain();
        if (!is_object($currentDomain) || !method_exists($currentDomain, 'getId')) {
            return null;
        }

        $currentDomainId = (int) $currentDomain->getId();
        foreach ($domains as $domain) {
            if ((int) ($domain['id'] ?? 0) === $currentDomainId) {
                return $currentDomainId;
            }
        }

        return null;
    }

    /**
     * Liefert die von YRewrite direkt dem Request-Host zugeordnete Domain.
     * Ein Fallback anhand des aktuellen Artikels wird bewusst vermieden.
     */
    public static function getCurrentFrontendDomain(): ?object
    {
        if (Core::isBackend() || !Addon::exists('yrewrite') || !class_exists(YRewrite::class)) {
            return null;
        }

        $host = YRewrite::getHost();
        if (!is_string($host) || trim($host) === '') {
            return null;
        }

        $domain = YRewrite::getDomainByName($host);
        return is_object($domain) ? $domain : null;
    }

    /**
     * Liefert die zuerst angelegte YRewrite-Domain (kleinste ID).
     * Ohne YRewrite wird die Standard-ID 1 verwendet.
     */
    public static function getPrimaryDomainId(): int
    {
        $primaryDomain = self::getPrimaryDomainConfig();
        return $primaryDomain !== null ? (int) $primaryDomain['id'] : 1;
    }

    public static function getPrimaryDomainClangId(): int
    {
        $primaryDomain = self::getPrimaryDomainConfig();
        if ($primaryDomain !== null) {
            $clangId = (int) ($primaryDomain['clang_start'] ?? 0);
            if ($clangId > 0) {
                return $clangId;
            }
        }

        return Language::getStartId();
    }

    /** @return array<string, mixed>|null */
    private static function getPrimaryDomainConfig(): ?array
    {
        $primaryDomain = null;
        foreach (self::getDomains() as $domain) {
            if ($primaryDomain === null || (int) $domain['id'] < (int) $primaryDomain['id']) {
                $primaryDomain = $domain;
            }
        }

        return $primaryDomain;
    }

    /** @return array<string, mixed>|null */
    public static function getActiveDomain(): ?array
    {
        $activeDomainId = self::getActiveDomainId();
        $domains = self::getDomains();

        foreach ($domains as $domain) {
            if ((int) $domain['id'] === $activeDomainId) {
                return $domain;
            }
        }

        return null;
    }

    public static function domainExists(int $domainId): bool
    {
        if (!Addon::exists('yrewrite')) {
            return false;
        }

        $sql = Sql::factory();
        try {
            $sql->setQuery('SELECT id FROM ' . Core::TABLE_PREFIX . 'yrewrite_domain' . ' WHERE id = ?', [$domainId]);
            return $sql->getRows() > 0;
        } catch (SqlException $e) {
            return false;
        }
    }

    /** The switch between the domains, empty with a single domain. */
    public static function renderDomainTabs(int $activeDomainId): string
    {
        if (!self::isMultiDomain()) {
            return '';
        }

        $items = [];
        foreach (self::getDomains() as $domain) {
            $items[] = new SegmentedControlItem(
                (string) $domain['domain'],
                Url::currentBackendPage(['domain_id' => (int) $domain['id']]),
                (int) $domain['id'] === $activeDomainId,
            );
        }

        return '<div class="jsonld-switch">' . (string) new SegmentedControl(I18n::rawMsg('jsonld_manager_domain_switch'), $items)->render()
            . '<p class="jsonld-note">' . I18n::msg('jsonld_manager_domain_note') . '</p></div>';
    }

    /** The active domain for the page title, empty with a single domain. */
    public static function renderDomainDisplay(): string
    {
        $activeDomain = self::isMultiDomain() ? self::getActiveDomain() : null;

        return $activeDomain ? ' <small>(' . escape((string) $activeDomain['domain']) . ')</small>' : '';
    }

    public static function getBaseUrl(?int $domainId = null): string
    {
        $domain = null;

        if (Addon::exists('yrewrite')) {
            $domains = self::getDomains();

            if ($domainId !== null) {
                foreach ($domains as $item) {
                    if ((int) ($item['id'] ?? 0) === $domainId) {
                        $domain = $item['domain'] ?? null;
                        break;
                    }
                }
            } elseif (self::isMultiDomain()) {
                $activeDomain = self::getActiveDomain();
                $domain = $activeDomain['domain'] ?? null;
            } elseif (!empty($domains)) {
                $domain = $domains[0]['domain'] ?? null;
            }
        }

        if (is_string($domain) && trim($domain) !== '') {
            return self::normalizeBaseUrl($domain);
        }

        return rtrim((string) Url::absoluteBase(), '/');
    }

    private static function normalizeBaseUrl(string $domain): string
    {
        $domain = trim($domain);

        if (!preg_match('~^https?://~i', $domain)) {
            $scheme = str_contains($domain, '.local') ? 'http://' : 'https://';
            $domain = $scheme . $domain;
        }

        return rtrim($domain, '/');
    }

    /**
     * Prüft die "Weiterleitung intern"-Kette (yrewrite_url_type/yrewrite_redirection)
     * eines Artikels auf Zyklen bzw. übermäßige Länge, BEVOR YRewrite aufgerufen wird.
     *
     * Hintergrund: YRewrite::rewrite() löst interne Weiterleitungen rekursiv auf.
     * Zeigt eine Weiterleitungskette (z.B. nach dem Zusammenlegen zweier Domains) wieder
     * auf sich selbst, läuft YRewrite in eine Endlosrekursion und reißt das PHP
     * Memory-Limit ab (siehe FriendsOfREDAXO/jsonld_manager#16). Diese Prüfung läuft
     * komplett unabhängig von yrewrite und ist durch MAX_REDIRECT_CHAIN hart begrenzt.
     */
    public static function isRedirectChainSafe(int $articleId, int $clangId): bool
    {
        $visited = [];
        $currentId = $articleId;
        $currentClang = $clangId;

        for ($i = 0; $i < self::MAX_REDIRECT_CHAIN; ++$i) {
            $key = $currentId . '_' . $currentClang;
            if (isset($visited[$key])) {
                // Zyklus entdeckt
                return false;
            }
            $visited[$key] = true;

            try {
                $sql = Sql::factory();
                $sql->setQuery(
                    'SELECT yrewrite_url_type, yrewrite_redirection FROM ' . Core::TABLE_PREFIX . 'article_translation WHERE article_id = ? AND language_id = ?',
                    [$currentId, $currentClang]
                );
            } catch (SqlException $e) {
                // Spalten/Tabelle nicht verfügbar -> keine Aussage möglich, konservativ als sicher werten
                return true;
            }

            if ($sql->getRows() === 0) {
                return true;
            }

            $urlType = (string) $sql->getValue('yrewrite_url_type');
            if ('REDIRECTION_INTERNAL' !== $urlType) {
                // Kette endet in einem echten Artikel oder externer Weiterleitung
                return true;
            }

            $target = (int) $sql->getValue('yrewrite_redirection');
            if ($target <= 0) {
                return true;
            }

            $currentId = $target;
            // yrewrite behält die Sprache der Weiterleitung bei
        }

        // Kette länger als MAX_REDIRECT_CHAIN -> als potenziell gefährlich behandeln
        return false;
    }

    /**
     * Liefert die volle Artikel-URL über YRewrite, sofern die interne
     * Weiterleitungskette des Artikels als sicher geprüft wurde. Andernfalls
     * wird auf eine einfache article_id-URL zurückgefallen, um eine
     * Endlosrekursion in YRewrite::rewrite() zu vermeiden.
     */
    public static function getSafeArticleUrl(int $articleId, ?int $clangId = null): string
    {
        $clangId ??= Language::getStartId();

        if (
            Addon::exists('yrewrite')
            && self::isRedirectChainSafe($articleId, $clangId)
        ) {
            $url = YRewrite::getFullUrlByArticleId($articleId, $clangId);

            // relative without a configured YRewrite domain
            return str_starts_with($url, '/') ? self::getBaseUrl() . $url : $url;
        }

        return Url::frontendController() . '?article_id=' . $articleId;
    }
}

