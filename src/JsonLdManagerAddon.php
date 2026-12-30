<?php

namespace FriendsOfRedaxo\JsonLdManager;

use Override;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Addon\ExtensionPoint\AddonsBooted;
use Redaxo\Core\Addon\OwnedSchema;
use Redaxo\Core\Backend\Controller;
use Redaxo\Core\Backend\MainPage;
use Redaxo\Core\Backend\Page;
use Redaxo\Core\Core;
use Redaxo\Core\Database\Column;
use Redaxo\Core\Database\Exception\SqlException;
use Redaxo\Core\Database\Index;
use Redaxo\Core\Database\Sql;
use Redaxo\Core\Database\Table;
use Redaxo\Core\ExtensionPoint\Extension;
use Redaxo\Core\ExtensionPoint\ExtensionLevel;
use Redaxo\Core\Http\ExtensionPoint\ResponseOutputFilter;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Security\Permission;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\View\Asset;

final class JsonLdManagerAddon extends Addon
{
    /** Same keys as in version 1.x, so that a configuration taken over from REDAXO 5 stays valid. */
    public protected(set) array $defaultConfig = [
        'settings' => [
            'auto_output' => true,
            'debug_mode' => false,
            'output_position' => 'head_end',
        ],
        'whitelist' => [
            'get_params' => ['marke', 'kategorie', 'her', 'typ', 'model', 'size', 'color'],
            'media_types' => ['base_1200', 'base_0800', 'base_0600'],
        ],
        'schemas' => [
            'default_type' => 'WebPage',
            'enabled_types' => ['WebPage', 'BreadcrumbList', 'Organization', 'Product', 'FAQPage', 'ItemList'],
        ],
        'localbusiness_schema' => [
            'contactPoint' => [
                'telephone' => '',
                'email' => '',
                'contactType' => '',
                'availableLanguage' => '',
                'areaServed' => '',
            ],
        ],
    ];

    #[Override]
    public function boot(): void
    {
        if (Core::isFrontend()) {
            // after YRewrite has resolved the domain and the paths
            Extension::register(AddonsBooted::class, static function (): void {
                $route = LlmsTxt::resolveEndpointRequest(Request::server('REQUEST_URI', 'string'));
                if (null !== $route) {
                    LlmsTxt::sendResponse($route['domain_id'], $route['clang_id']);
                }
            }, ExtensionLevel::Late);
            Extension::register(ResponseOutputFilter::class, static fn (ResponseOutputFilter $ep): string => HeadOutput::add($ep->subject));

            return;
        }

        if (!Core::isBackend()) {
            return;
        }

        Permission::register('jsonld_manager[]', I18n::msg('jsonld_manager_perm'));

        if (!Core::getUser()) {
            return;
        }
        Extension::register(AddonsBooted::class, function (): void {
            if ('jsonld_manager' === Controller::getCurrentPagePart(1)) {
                Asset::requireBootstrapCompat();
                Asset::addCssFile($this->getAssetsUrl('jsonld_manager.css'));
                Asset::addJsFile($this->getAssetsUrl('jsonld_manager.js'), [Asset::JS_DEFERED => true]);
            }
        }, ExtensionLevel::Late);
    }

    #[Override]
    public function getPages(): iterable
    {
        $page = new MainPage('addons', $this->name, I18n::msg('jsonld_manager_title'));
        $page->setIcon('rex-icon fa-solid fa-code');
        $page->setRequiredPermissions('jsonld_manager[]');

        $sub = fn (string $key, string $file): Page => new Page($key, I18n::msg('jsonld_manager_page_' . str_replace('-', '_', $key)))->setSubPath($this->getPath($file));

        $page->addSubpage($sub('article', 'pages/article_jsonld.php'));
        if (self::hasUrlProfiles()) {
            $page->addSubpage($sub('dynamic_urls', 'pages/dynamic_urls.php'));
        }

        $global = new Page('settings_global', I18n::msg('jsonld_manager_page_settings_global'));
        foreach (['schemas', 'global_website', 'global_person', 'global_localbusiness', 'global_llms_txt'] as $key) {
            $global->addSubpage($sub($key, 'pages/' . $key . '.php'));
        }
        $page->addSubpage($global);

        $settings = new Page('settings', I18n::msg('jsonld_manager_page_settings'));
        $settings->addSubpage($sub('setting', 'pages/settings.php'));
        if (LanguageConfig::isMultilingual()) {
            $settings->addSubpage($sub('language-copy', 'pages/settings_language_copy.php'));
        }
        $settings->addSubpage($sub('export-import', 'pages/settings_export_import.php'));
        $settings->addSubpage($sub('legacy-integration', 'pages/setting_legacy_meta_integration.php'));
        $page->addSubpage($settings);

        $info = new Page('info', I18n::msg('jsonld_manager_page_info'));
        foreach (['help' => 'README.md', 'changelog' => 'CHANGELOG.md', 'license' => 'LICENSE.md'] as $key => $file) {
            $info->addSubpage($sub($key, $file));
        }
        $page->addSubpage($info);

        yield $page;
    }

    #[Override]
    public function install(): void
    {
        self::table('jsonld_schemas')
            ->ensureColumn(new Column('article_id', 'int(10) unsigned'))
            ->ensureColumn(new Column('clang_id', 'int(10) unsigned', default: '1'))
            ->ensureColumn(new Column('domain_id', 'int(10) unsigned', true))
            ->ensureColumn(new Column('schema_type', 'varchar(100)'))
            ->ensureColumn(new Column('active', 'tinyint(1)', default: '1'))
            ->ensureColumn(new Column('priority', 'int(3)', default: '100'))
            ->ensureColumn(new Column('config', 'longtext', true))
            ->ensureColumn(new Column('created', 'datetime'))
            ->ensureColumn(new Column('modified', 'datetime'))
            ->ensureIndex(new Index('article_clang_domain', ['article_id', 'clang_id', 'domain_id']))
            ->ensureIndex(new Index('schema_type', ['schema_type']))
            ->ensureIndex(new Index('active', ['active']))
            ->ensureIndex(new Index('domain_id', ['domain_id']))
            ->ensure();

        self::table('jsonld_localbusiness_branches')
            ->ensureColumn(new Column('branch_name', 'varchar(255)'))
            ->ensureColumn(new Column('clang_id', 'int(10) unsigned', default: '1'))
            ->ensureColumn(new Column('domain_id', 'int(10) unsigned', true))
            ->ensureColumn(new Column('is_main_branch', 'tinyint(1)', default: '0'))
            ->ensureColumn(new Column('sort_order', 'int(10)', default: '100'))
            ->ensureColumn(new Column('config', 'longtext', true))
            ->ensureColumn(new Column('created', 'datetime'))
            ->ensureColumn(new Column('modified', 'datetime'))
            ->ensureIndex(new Index('clang_domain', ['clang_id', 'domain_id']))
            ->ensureIndex(new Index('is_main_branch', ['is_main_branch']))
            ->ensureIndex(new Index('sort_order', ['sort_order']))
            ->ensureIndex(new Index('domain_id', ['domain_id']))
            ->ensure();

        self::table('jsonld_url_profile_mappings')
            ->ensureColumn(new Column('url_profile_id', 'int(10) unsigned'))
            ->ensureColumn(new Column('domain_id', 'int(10) unsigned', true))
            ->ensureColumn(new Column('schema_type', 'varchar(100)'))
            ->ensureColumn(new Column('active', 'tinyint(1)', default: '1'))
            ->ensureColumn(new Column('field_mappings', 'longtext', true))
            ->ensureColumn(new Column('created', 'datetime'))
            ->ensureColumn(new Column('modified', 'datetime'))
            ->ensureIndex(new Index('profile_schema_domain', ['url_profile_id', 'schema_type', 'domain_id'], Index::UNIQUE))
            ->ensureIndex(new Index('url_profile_id', ['url_profile_id']))
            ->ensureIndex(new Index('schema_type', ['schema_type']))
            ->ensureIndex(new Index('active', ['active']))
            ->ensureIndex(new Index('domain_id', ['domain_id']))
            ->ensure();
    }

    #[Override]
    public function getOwnedSchema(): OwnedSchema
    {
        return new OwnedSchema(tables: [
            Core::TABLE_PREFIX . 'jsonld_schemas',
            Core::TABLE_PREFIX . 'jsonld_localbusiness_branches',
            Core::TABLE_PREFIX . 'jsonld_url_profile_mappings',
        ]);
    }

    /** Whether the URL addon is there and has at least one profile. */
    public static function hasUrlProfiles(): bool
    {
        if (!Addon::exists('url')) {
            return false;
        }

        try {
            return [] !== Sql::factory()->getArray('SELECT id FROM ' . Core::TABLE_PREFIX . 'url_generator_profile LIMIT 1');
        } catch (SqlException) {
            return false;
        }
    }

    /** @param non-empty-string $name */
    private static function table(string $name): Table
    {
        return Table::get(Core::TABLE_PREFIX . $name)->ensurePrimaryIdColumn();
    }
}
