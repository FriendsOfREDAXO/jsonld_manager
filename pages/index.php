<?php

use FriendsOfRedaxo\JsonLdManager\DomainConfig;
use FriendsOfRedaxo\JsonLdManager\JsonLdManagerAddon;
use Redaxo\Core\Backend\Controller;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\View\View;

use function Redaxo\Core\View\escape;

echo View::title(I18n::msg('jsonld_manager_title') . ' <small>v' . escape(JsonLdManagerAddon::instance()->getVersion()) . '</small>' . DomainConfig::renderDomainDisplay());

Controller::includeCurrentPageSubPath();
