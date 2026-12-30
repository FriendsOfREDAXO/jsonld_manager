<?php

namespace FriendsOfRedaxo\JsonLdManager;

use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Http\Session;
use Redaxo\Core\Language\Language;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\View\Component\SegmentedControl;
use Redaxo\Core\View\Component\SegmentedControlItem;


class LanguageConfig
{
    private const SESSION_KEY = 'jsonld_manager_active_clang_id';

    /**
     * @param array<int, int>|null $allowedClangIds
     * @return array<int, Language>
     */
    public static function getClangs(?array $allowedClangIds = null): array
    {
        $clangs = Language::getAll(true);
        if ($allowedClangIds === null) {
            return $clangs;
        }

        $allowedClangIds = array_map('intval', $allowedClangIds);
        return array_values(array_filter(
            $clangs,
            static fn (Language $clang): bool => in_array((int) $clang->id, $allowedClangIds, true)
        ));
    }

    public static function isMultilingual(): bool
    {
        return count(self::getClangs()) > 1;
    }

    /** @param array<int, int>|null $allowedClangIds */
    public static function getActiveClangId(?array $allowedClangIds = null): int
    {
        $allowedClangs = self::getClangs($allowedClangIds);
        $allowedIds = array_map(static fn (Language $clang): int => (int) $clang->id, $allowedClangs);
        $requested = Request::request('clang', 'int', 0);
        if ($requested <= 0) {
            $requested = Request::request('clang_id', 'int', 0);
        }
        if ($requested > 0 && in_array($requested, $allowedIds, true) && Language::exists($requested)) {
            $clang = Language::get($requested);
            if ($clang && $clang->isOnline()) {
                Session::getAttributes()->set(self::SESSION_KEY, $requested);
                return $requested;
            }
        }

        $sessionClangId = (int) Session::getAttributes()->get(self::SESSION_KEY, 0);
        if ($sessionClangId > 0 && in_array($sessionClangId, $allowedIds, true) && Language::exists($sessionClangId)) {
            $sessionClang = Language::get($sessionClangId);
            if ($sessionClang && $sessionClang->isOnline()) {
                return $sessionClangId;
            }
        }

        $fallbackClangId = Language::getCurrentId();
        if (!in_array($fallbackClangId, $allowedIds, true) && $allowedClangs !== []) {
            $fallbackClangId = (int) $allowedClangs[0]->id;
        }
        Session::getAttributes()->set(self::SESSION_KEY, $fallbackClangId);
        return $fallbackClangId;
    }

    /**
     * @param array<string, mixed> $default
     * @return array<string, mixed>
     */
    public static function getLocalizedConfig(Addon $addon, string $baseKey, int $clangId, array $default = []): array
    {
        $localized = $addon->getConfig(self::localizedKey($baseKey, $clangId), null);
        if (is_array($localized)) {
            return $localized;
        }

        $legacy = $addon->getConfig($baseKey, null);
        if (is_array($legacy)) {
            return $legacy;
        }

        return $default;
    }

    /** @param array<string, mixed> $config */
    public static function setLocalizedConfig(Addon $addon, string $baseKey, int $clangId, array $config): void
    {
        $addon->setConfig(self::localizedKey($baseKey, $clangId), $config);
    }

    /** @param array<int, int>|null $allowedClangIds */
    public static function renderClangTabs(int $activeClangId, ?array $allowedClangIds = null): string
    {
        $clangs = self::getClangs($allowedClangIds);
        if (count($clangs) <= 1) {
            return '';
        }

        $items = [];
        foreach ($clangs as $clang) {
            $items[] = new SegmentedControlItem(
                I18n::translate($clang->name, false),
                Url::currentBackendPage(['clang' => $clang->id]),
                $clang->id === $activeClangId,
                $clang->isOnline(),
            );
        }

        return '<div class="jsonld-switch">' . (string) new SegmentedControl(I18n::rawMsg('jsonld_manager_languages'), $items)->render() . '</div>';
    }

    private static function localizedKey(string $baseKey, int $clangId): string
    {
        return $baseKey . '_clang_' . $clangId;
    }
}

