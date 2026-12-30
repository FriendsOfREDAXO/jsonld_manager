<?php

namespace FriendsOfRedaxo\JsonLdManager;

use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Config;
use Redaxo\Core\Filesystem\File;
use Redaxo\Core\Filesystem\Path;
use Redaxo\Core\Http\Response;
use Redaxo\Core\Language\Language;
use Yakamara\YRewrite\YRewrite;


final class LlmsTxt
{
    private const CONFIG_NAMESPACE = 'jsonld_manager';
    private const LEGACY_CONTENT_KEY = 'llms_txt_content';
    private const LEGACY_FILE_BACKUP_KEY = 'llms_txt_legacy_file_content';

    public static function getContent(int $domainId, int $clangId): string
    {
        return self::stripBom((string) Config::get(self::CONFIG_NAMESPACE, self::getContentKey($domainId, $clangId), ''));
    }

    public static function setContent(int $domainId, int $clangId, string $content): void
    {
        Config::set(self::CONFIG_NAMESPACE, self::getContentKey($domainId, $clangId), self::stripBom($content));
    }

    public static function deleteContent(int $domainId, int $clangId): void
    {
        Config::set(self::CONFIG_NAMESPACE, self::getContentKey($domainId, $clangId), '');
    }

    public static function hasContent(int $domainId, int $clangId): bool
    {
        return trim(self::getContent($domainId, $clangId)) !== '';
    }

    public static function getInitialTemplateShownKey(int $domainId, int $clangId): string
    {
        return 'llms_txt_initial_template_shown_domain_' . max(1, $domainId) . '_clang_' . max(1, $clangId);
    }

    /**
     * @return array{domain_id: int, clang_id: int}|null
     */
    public static function resolveEndpointRequest(string $requestUri): ?array
    {
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }

        $isLanguagePathCandidate = str_ends_with($path, '/llms.txt');
        $filename = basename($path);
        $isFallbackFilenameCandidate = str_starts_with($filename, 'llms_')
            && str_ends_with($filename, '.txt');
        if (!$isLanguagePathCandidate && !$isFallbackFilenameCandidate) {
            return null;
        }

        if (!Addon::exists('yrewrite') || DomainConfig::getDomains() === []) {
            $startClangId = Language::getStartId();
            if ($path === '/llms.txt') {
                return ['domain_id' => 1, 'clang_id' => $startClangId];
            }

            foreach (Language::getAll(true) as $clang) {
                $clangId = (int) $clang->id;
                if ($clangId === $startClangId) {
                    continue;
                }
                if ($path === '/llms_' . rawurlencode((string) $clang->code) . '.txt') {
                    return ['domain_id' => 1, 'clang_id' => $clangId];
                }
            }

            return null;
        }

        $domain = DomainConfig::getCurrentFrontendDomain();
        if (!is_object($domain) || !method_exists($domain, 'getId')) {
            return null;
        }

        $domainId = (int) $domain->getId();
        foreach (self::getSupportedOnlineClangs($domain) as $clang) {
            $clangId = (int) $clang->id;
            if ($path === self::getYRewriteEndpointPath($domain, $clangId)) {
                return ['domain_id' => $domainId, 'clang_id' => $clangId];
            }
        }

        return null;
    }

    /** @return never */
    public static function sendResponse(int $domainId, int $clangId): never
    {
        $content = self::getContent($domainId, $clangId);

        Response::setHeader('X-Content-Type-Options', 'nosniff');
        if (trim($content) === '') {
            Response::setStatus(Response::HTTP_NOT_FOUND);
            Response::sendContent('', 'text/plain; charset=UTF-8');
            exit;
        }

        Response::setStatus(Response::HTTP_OK);
        Response::sendContent($content, 'text/plain; charset=UTF-8');
        exit;
    }

    public static function getPublicPath(int $domainId, int $clangId): string
    {
        if (Addon::exists('yrewrite') && class_exists(YRewrite::class)) {
            $domain = YRewrite::getDomainById($domainId);
            if (is_object($domain)) {
                return self::getYRewriteEndpointPath($domain, $clangId);
            }
        }

        if ($clangId === Language::getStartId()) {
            return '/llms.txt';
        }

        $clang = Language::get($clangId);
        return $clang instanceof Language
            ? '/llms_' . rawurlencode((string) $clang->code) . '.txt'
            : '/llms.txt';
    }

    /** @return array<int, int> */
    public static function getSupportedClangIds(int $domainId): array
    {
        $onlineIds = array_map(
            static fn (Language $clang): int => (int) $clang->id,
            Language::getAll(true)
        );

        if (!Addon::exists('yrewrite') || !class_exists(YRewrite::class)) {
            return $onlineIds;
        }

        $domain = YRewrite::getDomainById($domainId);
        if (!is_object($domain) || !method_exists($domain, 'getClangs')) {
            return $onlineIds;
        }

        $domainIds = array_map('intval', (array) $domain->getClangs());
        return array_values(array_intersect($onlineIds, $domainIds));
    }

    private static function getContentKey(int $domainId, int $clangId): string
    {
        return 'llms_txt_content_domain_' . max(1, $domainId) . '_clang_' . max(1, $clangId);
    }

    /** @return array<int, Language> */
    private static function getSupportedOnlineClangs(object $domain): array
    {
        $domainId = method_exists($domain, 'getId') ? (int) $domain->getId() : 0;
        $supportedIds = self::getSupportedClangIds($domainId);
        return array_values(array_filter(
            Language::getAll(true),
            static fn (Language $clang): bool => in_array((int) $clang->id, $supportedIds, true)
        ));
    }

    private static function getYRewriteEndpointPath(object $domain, int $clangId): string
    {
        $domainName = method_exists($domain, 'getName') ? (string) $domain->getName() : '';
        $startId = method_exists($domain, 'getStartId') ? (int) $domain->getStartId() : 0;
        $domainPath = method_exists($domain, 'getPath') ? (string) $domain->getPath() : '/';
        $startPaths = (array) (YRewrite::$paths['paths'][$domainName][$startId] ?? []);

        if (array_key_exists($clangId, $startPaths)) {
            $clangPath = (string) $startPaths[$clangId];
            return self::joinEndpointPath($domainPath . $clangPath, 'llms.txt');
        }

        $startClangId = method_exists($domain, 'getStartClang') ? (int) $domain->getStartClang() : 0;
        if ($clangId === $startClangId) {
            return self::joinEndpointPath($domainPath, 'llms.txt');
        }

        $clang = Language::get($clangId);
        $filename = $clang instanceof Language
            ? 'llms_' . rawurlencode((string) $clang->code) . '.txt'
            : 'llms.txt';

        return self::joinEndpointPath($domainPath, $filename);
    }

    private static function joinEndpointPath(string $basePath, string $filename): string
    {
        $basePath = trim($basePath, '/');
        return '/' . ($basePath !== '' ? $basePath . '/' : '') . $filename;
    }

    private static function stripBom(string $content): string
    {
        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }
}

