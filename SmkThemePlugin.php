<?php

namespace APP\plugins\themes\smkTheme;

use APP\core\Application;
use APP\facades\Repo;
use APP\submission\Submission;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PKP\core\PKPApplication;
use PKP\plugins\Hook;
use PKP\plugins\ThemePlugin;
use PKP\statistics\PKPStatisticsHelper;
use PKP\submissionFile\SubmissionFile;

class SmkThemePlugin extends ThemePlugin
{

    private const STATS_CACHE_TTL = 900;

    private const ARTICLE_METRICS_CACHE_TTL = 300;

    private const ARTICLE_META_CACHE_TTL = 86400;

    private const REF_LINKS_CACHE_TTL = 2592000;

    private const ACTIVATION_SALT = '8f07125009f8052c7f4111e3a2a32fe0';
    private const ACTIVATION_HASH = 'bfc414dfa539c2c885648c27b1714461c18f907a72b4a421f7baf0da7859e8c2';

    private ?array $requestUrlsCache = null;

    private array $submissionsSigCache = [];

    private bool $docsViewerAssetsRegistered = false;

    private bool $canonicalHeaderAdded = false;

    public function init(): void
    {
        $this->setParent('defaultthemeplugin');

        $this->registerThemeOptions();

        if (!$this->isThemeActivated()) {
            Hook::add('TemplateManager::display', [$this, 'renderLockedNoticeData']);
            return;
        }

        if (method_exists($this, 'removeStyle')) {
            $this->removeStyle('font');
        }

        $this->addStyle(
            'smk-frontiers-font',
            'https://fonts.googleapis.com/css2?family=Nunito+Sans:ital,opsz,wght@0,6..12,300..800;1,6..12,300..800&display=swap',
            ['baseUrl' => '']
        );
        $this->addStyle('smk-custom', 'styles/custom.css?v=' . $this->assetVersion('styles/custom.css'));
        $this->addScript('smk-logout-guard', 'js/kisi-logout-guard.js?v=' . $this->assetVersion('js/kisi-logout-guard.js'), ['contexts' => ['frontend', 'backend']]);
        $this->addScript('smk-theme', 'js/kisi-theme.js?v=' . $this->assetVersion('js/kisi-theme.js'));

        $this->emitSecurityHeaders();

        Hook::add('LoadHandler', [$this, 'loadDocsViewerHandler']);
        Hook::add('TemplateManager::setupBackendPage', [$this, 'onSetupBackendDocsViewer']);
        Hook::add('TemplateManager::display', [$this, 'loadTemplateData']);
    }

    private function emitSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        header('Cache-Control: private, no-cache, no-store, must-revalidate, max-age=0', true);
        header('Pragma: no-cache', true);
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT', true);
        header('X-Frame-Options: SAMEORIGIN', true);
        header('X-Content-Type-Options: nosniff', true);
        header('Referrer-Policy: strict-origin-when-cross-origin', true);

        $hasFrameAncestors = false;
        foreach (headers_list() as $hdr) {
            if (stripos($hdr, 'Content-Security-Policy:') === 0 && stripos($hdr, 'frame-ancestors') !== false) {
                $hasFrameAncestors = true;
                break;
            }
        }
        if (!$hasFrameAncestors) {
            header("Content-Security-Policy: frame-ancestors 'self'", false);
        }
    }

    public function loadDocsViewerHandler(string $hookName, array $args)
    {
        $page = (string) ($args[0] ?? '');
        if (strcasecmp($page, 'kisiDocsViewer') !== 0) {
            return Hook::CONTINUE;
        }

        $args[3] = new SmkDocsViewerHandler($this);
        return Hook::ABORT;
    }

    public function onSetupBackendDocsViewer(string $hookName, array $args)
    {
        $request = Application::get()->getRequest();
        $templateMgr = $request ? \APP\template\TemplateManager::getManager($request) : null;
        $this->injectBackendDocsViewerAssets($templateMgr, $request);
        return Hook::CONTINUE;
    }

    public function isEditorialUser($request, ?int $contextId = null): bool
    {
        if (!$request) {
            return false;
        }
        $user = $request->getUser();
        if (!$user) {
            return false;
        }

        if ($contextId === null) {
            $context = $request->getContext();
            $contextId = $context ? (int) $context->getId() : PKPApplication::SITE_CONTEXT_ID;
        }

        $editorialRoles = [
            \PKP\security\Role::ROLE_ID_SITE_ADMIN,
            \PKP\security\Role::ROLE_ID_MANAGER,
            \PKP\security\Role::ROLE_ID_SUB_EDITOR,
        ];

        $router = $request->getRouter();
        $handler = ($router && method_exists($router, 'getHandler')) ? $router->getHandler() : null;
        if ($handler && method_exists($handler, 'getAuthorizedContextObject')) {
            $ctxRoles = (array) $handler->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES);
            if (!empty($ctxRoles) && array_intersect($editorialRoles, array_map('intval', $ctxRoles))) {
                return true;
            }
        }

        if (method_exists($user, 'hasRole')) {
            if ($user->hasRole($editorialRoles, $contextId) || $user->hasRole([\PKP\security\Role::ROLE_ID_SITE_ADMIN], PKPApplication::CONTEXT_ID_NONE)) {
                return true;
            }
        }

        if (method_exists($user, 'getRoles')) {
            foreach ((array) $user->getRoles($contextId) as $roleObj) {
                if (is_object($roleObj) && method_exists($roleObj, 'getId') && in_array((int) $roleObj->getId(), $editorialRoles, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function injectBackendDocsViewerAssets($templateMgr, $request): void
    {
        if ($this->docsViewerAssetsRegistered || !$templateMgr || !$request) {
            return;
        }

        try {
            $context = $request->getContext();
            if (!$context) {
                return;
            }

            $contextId = (int) $context->getId();
            if (!$this->isEditorialUser($request, $contextId)) {
                return;
            }

            $router = $request->getRouter();
            if (!$router || !method_exists($router, 'getRequestedPage')) {
                return;
            }

            $page = strtolower((string) $router->getRequestedPage($request));
            if (!in_array($page, ['dashboard', 'dashboards', 'workflow', 'submissions'], true)) {
                return;
            }

            $dispatcher = $request->getDispatcher();
            if (!$dispatcher) {
                return;
            }

            $basePluginUrl = rtrim((string) $request->getBaseUrl(), '/') . '/' . ltrim((string) $this->getPluginPath(), '/');
            $cssUrl = $basePluginUrl . '/styles/kisi-docs-viewer.css?v=' . $this->assetVersion('styles/kisi-docs-viewer.css');
            $jsUrl = $basePluginUrl . '/js/kisi-docs-viewer.js?v=' . $this->assetVersion('js/kisi-docs-viewer.js');

            $config = [
                'endpoints' => [
                    'listFiles' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiDocsViewer', 'listFiles'),
                    'viewFile' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiDocsViewer', 'viewFile'),
                    'streamPdf' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiDocsViewer', 'streamPdf'),
                ],
                'stageSubmissionId' => defined('WORKFLOW_STAGE_ID_SUBMISSION') ? (int) WORKFLOW_STAGE_ID_SUBMISSION : 1,
                'stageReviewId' => defined('WORKFLOW_STAGE_ID_EXTERNAL_REVIEW') ? (int) WORKFLOW_STAGE_ID_EXTERNAL_REVIEW : 3,
            ];
            $configJson = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            if (!is_string($configJson)) {
                return;
            }

            if (method_exists($templateMgr, 'addStyleSheet')) {
                $templateMgr->addStyleSheet('kisiDocsViewerCss', $cssUrl, ['contexts' => ['backend']]);
            }
            if (method_exists($templateMgr, 'addJavaScript')) {
                $templateMgr->addJavaScript(
                    'kisiDocsViewerConfig',
                    'window.KisiDocsViewerConfig = ' . $configJson . ';',
                    ['inline' => true, 'contexts' => ['backend'], 'priority' => 92]
                );
                $templateMgr->addJavaScript(
                    'kisiDocsViewerScript',
                    $jsUrl,
                    ['contexts' => ['backend'], 'priority' => 102]
                );
            }

            $this->docsViewerAssetsRegistered = true;
        } catch (\Throwable $e) {
            error_log('[smkTheme] DocsViewer asset inject failed: ' . $e->getMessage());
        }
    }

    private function assetVersion(string $relativePath): string
    {
        $filePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        return is_file($filePath) ? (string) filemtime($filePath) : '1';
    }

    private function isThemeActivated(): bool
    {
        $rawToken = trim((string) $this->getOption('activationToken'));
        if ($rawToken === '' && class_exists(\PKP\config\Config::class)) {
            $rawToken = trim((string) \PKP\config\Config::getVar('kisi', 'activation_token', ''));
        }
        if ($rawToken === '') {
            return false;
        }

        $candidateHash = hash('sha256', self::ACTIVATION_SALT . ':' . strtoupper($rawToken));
        return hash_equals(self::ACTIVATION_HASH, $candidateHash);
    }

    public function renderLockedNoticeData(string $hookName, array $args): int
    {
        $templateMgr = $args[0] ?? null;
        if ($templateMgr) {
            $templateMgr->assign('kisiThemeActivated', false);
        }
        return Hook::CONTINUE;
    }

    public function getDisplayName(): string
    {
        return __('plugins.themes.smkTheme.name');
    }

    public function getDescription(): string
    {
        return __('plugins.themes.smkTheme.description');
    }

    private function registerThemeOptions(): void
    {
        $this->addOption('activationToken', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.activationToken.label'),
            'description' => __('plugins.themes.smkTheme.option.activationToken.description'),
            'default' => '',
        ]);

        $this->addOption('heroScopeText', 'FieldTextarea', [
            'label' => __('plugins.themes.smkTheme.option.heroScopeText.label'),
            'description' => __('plugins.themes.smkTheme.option.heroScopeText.description'),
            'default' => 'Every Result Matters to Enhance Our Perspective, Policy, and Practice in Health, Medicine, and Biomedicine.',
        ]);

        $this->addOption('heroPrimaryCtaLabel', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.heroPrimaryCtaLabel.label'),
            'default' => 'Submit your research',
        ]);

        $this->addOption('heroSecondaryCtaLabel', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.heroSecondaryCtaLabel.label'),
            'default' => 'Explore all articles',
        ]);

        $this->addOption('heroAcceptanceRate', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.heroAcceptanceRate.label'),
            'description' => __('plugins.themes.smkTheme.option.heroAcceptanceRate.description'),
            'default' => '75%',
        ]);

        $this->addOption('heroFirstDecisionDays', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.heroFirstDecisionDays.label'),
            'description' => __('plugins.themes.smkTheme.option.heroFirstDecisionDays.description'),
            'default' => '18',
        ]);

        $this->addOption('heroAcceptDays', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.heroAcceptDays.label'),
            'description' => __('plugins.themes.smkTheme.option.heroAcceptDays.description'),
            'default' => '41',
        ]);

        $this->addOption('heroShowStatsBar', 'FieldOptions', [
            'label' => __('plugins.themes.smkTheme.option.heroShowStatsBar.label'),
            'options' => [
                [
                    'value' => true,
                    'label' => __('plugins.themes.smkTheme.option.heroShowStatsBar.option'),
                ],
            ],
            'default' => true,
        ]);

        $this->addOption('statsLaunchLabel', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.statsLaunchLabel.label'),
            'description' => __('plugins.themes.smkTheme.option.statsLaunchLabel.description'),
            'default' => 'January 2024',
        ]);

        $this->addOption('securityAntiMirrorEnabled', 'FieldOptions', [
            'label' => __('plugins.themes.smkTheme.option.securityAntiMirrorEnabled.label'),
            'options' => [
                [
                    'value' => true,
                    'label' => __('plugins.themes.smkTheme.option.securityAntiMirrorEnabled.option'),
                ],
            ],
            'default' => true,
        ]);

        $this->addOption('securityOfficialHosts', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.securityOfficialHosts.label'),
            'description' => __('plugins.themes.smkTheme.option.securityOfficialHosts.description'),
            'default' => '',
        ]);

        $this->addOption('homepageRoleHubShow', 'FieldOptions', [
            'label' => __('plugins.themes.smkTheme.option.homepageRoleHubShow.label'),
            'options' => [
                [
                    'value' => true,
                    'label' => __('plugins.themes.smkTheme.option.homepageRoleHubShow.option'),
                ],
            ],
            'default' => true,
        ]);

        $this->addOption('roleHubAuthorsPagePath', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.roleHubAuthorsPagePath.label'),
            'description' => __('plugins.themes.smkTheme.option.roleHubAuthorsPagePath.description'),
            'default' => 'authors',
        ]);

        $this->addOption('roleHubEditorsPagePath', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.roleHubEditorsPagePath.label'),
            'description' => __('plugins.themes.smkTheme.option.roleHubEditorsPagePath.description'),
            'default' => 'editors-and-reviewers',
        ]);

        $this->addOption('roleHubCollaboratorsPagePath', 'FieldText', [
            'label' => __('plugins.themes.smkTheme.option.roleHubCollaboratorsPagePath.label'),
            'description' => __('plugins.themes.smkTheme.option.roleHubCollaboratorsPagePath.description'),
            'default' => 'collaborators',
        ]);
    }

    public function loadTemplateData(string $hookName, array $args): int
    {
        $templateMgr = $args[0] ?? null;
        $template = (string) ($args[1] ?? '');

        if (!$templateMgr) {
            return Hook::CONTINUE;
        }

        if (str_starts_with($template, 'layouts/backend') && method_exists($templateMgr, 'addJavaScript')) {
            $req = Application::get()->getRequest();
            $guardUrl = rtrim($req->getBaseUrl(), '/') . '/' . trim($this->getPluginPath(), '/') . '/js/kisi-logout-guard.js?v=' . $this->assetVersion('js/kisi-logout-guard.js');
            $templateMgr->addJavaScript('smk-logout-guard-backend', $guardUrl, ['contexts' => ['backend']]);
            $this->injectBackendDocsViewerAssets($templateMgr, $req);
            return Hook::CONTINUE;
        }

        if (!$this->isFrontendTemplate($template)) {
            return Hook::CONTINUE;
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) {
            return Hook::CONTINUE;
        }

        $contextId = (int) $context->getId();
        $contextPath = $context->getPath();

        if ($this->requestUrlsCache === null) {
            $dispatcher = Application::get()->getDispatcher();
            $this->requestUrlsCache = [
                'journalHome' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'index'),
                'archive' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'issue', 'archive'),
                'sdgCategory' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'catalog', 'category', ['sdgs']),
                'editorialTeam' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'about', 'editorialTeam'),
                'login' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'login'),
                'signOut' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'login', 'signOut'),
                'register' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'user', 'register'),
                'statistics' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'statistics'),
                'sdgIconBase' => rtrim($request->getBaseUrl(), '/') . '/' . trim($this->getPluginPath(), '/') . '/assets/img/sdg/',
            ];
        }
        $urls = $this->requestUrlsCache;

        $antiMirrorEnabled = $this->getOption('securityAntiMirrorEnabled');
        $antiMirrorEnabled = ($antiMirrorEnabled === null) ? true : (bool) $antiMirrorEnabled;
        $securityContext = $this->buildSecurityOriginContext($request, $contextPath, $templateMgr);
        $securityContext['enabled'] = $antiMirrorEnabled;
        $securityContext['brandName'] = (string) $context->getLocalizedName();

        if (
            $antiMirrorEnabled
            && !$this->canonicalHeaderAdded
            && str_starts_with($template, 'frontend/pages/')
            && !empty($securityContext['canonicalUrl'])
            && method_exists($templateMgr, 'addHeader')
        ) {
            $safeCanonical = htmlspecialchars((string) $securityContext['canonicalUrl'], ENT_QUOTES, 'UTF-8');
            $templateMgr->addHeader('smkCanonicalLink', '<link rel="canonical" href="' . $safeCanonical . '">');
            $this->canonicalHeaderAdded = true;
        }

        $payload = [
            'journalName' => (string) $context->getLocalizedName(),
            'urls' => $urls,
            'heroShowStatsBar' => (bool) $this->getOption('heroShowStatsBar'),
            'launchLabel' => trim((string) $this->getOption('statsLaunchLabel')) ?: 'January 2024',
            'security' => $securityContext,
        ];

        $protocol = strtolower((string) $request->getProtocol()) === 'https' ? 'https' : 'http';
        $dayStamp = date('Ymd');
        $stateSig = $this->getSubmissionsStateSignature($contextId);

        if ($template === 'frontend/pages/indexJournal.tpl') {
            $templateMgr->assign('kisiHeroOptions', $this->buildHeroOptions());
            $roleHubEnabled = $this->getOption('homepageRoleHubShow');
            $roleHubEnabled = ($roleHubEnabled === null) ? true : (bool) $roleHubEnabled;
            $roleHubGroups = $roleHubEnabled
                ? $this->buildHomepageRoleHubGroups($request, $contextPath, $contextId, $context, $urls)
                : [];
            $hasRoleFallback = false;
            foreach ($roleHubGroups as $rhGroup) {
                if (empty($rhGroup['fromStaticPage'])) {
                    $hasRoleFallback = true;
                    break;
                }
            }
            $templateMgr->assign('kisiRoleHubGroups', $roleHubGroups);
            $templateMgr->assign('kisiRoleHubHasFallback', $hasRoleFallback);
            $templateMgr->assign('kisiIsEditorialAdmin', $this->isEditorialUser($request, $contextId));
            $payload['pageType'] = 'home';
            $payload['homeStats'] = $this->getCachedData(
                "kisi_smk_home_stats_v5_{$contextId}_{$protocol}_{$dayStamp}_{$stateSig}",
                fn () => $this->computeHomeStats($request, $contextPath, $contextId)
            );
            $payload['submissionMetrics'] = $this->buildSubmissionMetricsLookup($contextId);
        } elseif ($this->isStatisticsRequest($request, $templateMgr)) {
            $payload['pageType'] = 'statistics';
            $payload['fullStats'] = $this->getCachedData(
                "kisi_smk_full_stats_v4_{$contextId}_{$protocol}_{$dayStamp}_{$stateSig}",
                fn () => $this->computeFullStatistics($request, $contextPath, $contextId)
            );
        } elseif (
            $template === 'frontend/pages/article.tpl'
            || str_ends_with($template, '/frontend/pages/article.tpl')
            || (
                $templateMgr->getTemplateVars('article')
                && str_ends_with($template, '/article.tpl')
            )
        ) {
            $payload['pageType'] = 'article';
            $payload['articleData'] = $this->computeArticlePageData($request, $contextPath, $contextId, $templateMgr);
        } elseif ($template === 'frontend/pages/catalogCategory.tpl' || str_ends_with($template, '/catalogCategory.tpl')) {
            $payload['pageType'] = 'catalogCategory';
            $payload['categoryArticleSdgs'] = $this->computeCatalogCategorySdgs($contextId, $templateMgr);
            $payload['submissionMetrics'] = $this->buildSubmissionMetricsLookup($contextId);
            $sdgSummary = $this->computeSdgCatalogData($request, $contextPath, $contextId, $templateMgr);
            if ($sdgSummary !== null) {
                $payload['sdgCatalogSummary'] = $sdgSummary;
            }
        } elseif ($template === 'frontend/pages/issue.tpl' || str_ends_with($template, '/issue.tpl')) {
            $payload['pageType'] = 'issue';
            $payload['submissionMetrics'] = $this->buildSubmissionMetricsLookup($contextId);
        }

        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $templateMgr->assign('kisiThemeActivated', true);
        $templateMgr->assign('kisiThemeDataJson', json_encode($payload, $jsonFlags) ?: '{}');

        return Hook::CONTINUE;
    }

    private function buildSecurityOriginContext($request, string $contextPath, $templateMgr): array
    {
        $configuredBase = '';
        if (class_exists(\PKP\config\Config::class)) {
            $configuredBase = trim((string) \PKP\config\Config::getVar('general', "base_url[{$contextPath}]", ''));
            if ($configuredBase === '') {
                $configuredBase = trim((string) \PKP\config\Config::getVar('general', 'base_url', ''));
            }
        }
        $officialBaseUrl = rtrim($configuredBase !== '' ? $configuredBase : (string) $request->getBaseUrl(), '/');

        $trustedHosts = [];
        $appendHostVariants = static function (string $host) use (&$trustedHosts): void {
            $h = strtolower(trim($host));
            if ($h === '') {
                return;
            }
            $h = preg_replace('/:\d+$/', '', $h) ?? $h;
            if ($h === '') {
                return;
            }
            if (!in_array($h, $trustedHosts, true)) {
                $trustedHosts[] = $h;
            }
            $isLocalOrIp = ($h === 'localhost' || filter_var($h, FILTER_VALIDATE_IP) !== false);
            if (!$isLocalOrIp) {
                $alt = str_starts_with($h, 'www.') ? substr($h, 4) : ('www.' . $h);
                if ($alt !== '' && !in_array($alt, $trustedHosts, true)) {
                    $trustedHosts[] = $alt;
                }
            }
        };

        $parsedOfficialHost = (string) (parse_url($officialBaseUrl, PHP_URL_HOST) ?? '');
        $appendHostVariants($parsedOfficialHost);

        $customHostsRaw = trim((string) $this->getOption('securityOfficialHosts'));
        if ($customHostsRaw !== '') {
            foreach (explode(',', $customHostsRaw) as $candidateHost) {
                $candidateHost = preg_replace('#^https?://#i', '', trim($candidateHost)) ?? '';
                $candidateHost = strtok($candidateHost, '/') ?: '';
                $appendHostVariants($candidateHost);
            }
        }

        if (empty($trustedHosts)) {
            $reqHost = (string) (parse_url((string) $request->getBaseUrl(), PHP_URL_HOST) ?? '');
            $appendHostVariants($reqHost);
        }

        $dispatcher = Application::get()->getDispatcher();
        $officialHomeUrl = $this->rebaseUrlToOfficialOrigin(
            (string) $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'index'),
            $officialBaseUrl
        );

        $rawCanonical = '';
        $articleObj = $templateMgr->getTemplateVars('article');
        if ($articleObj && method_exists($articleObj, 'getBestId')) {
            $rawCanonical = (string) $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'article', 'view', [$articleObj->getBestId()]);
        } else {
            $issueObj = $templateMgr->getTemplateVars('issue');
            if ($issueObj && method_exists($issueObj, 'getBestIssueId') && (string) $request->getRequestedPage() === 'issue') {
                $rawCanonical = (string) $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'issue', 'view', [$issueObj->getBestIssueId()]);
            } else {
                $rawCanonical = (string) $request->getRequestPath();
            }
        }

        $canonicalUrl = $this->rebaseUrlToOfficialOrigin($rawCanonical, $officialBaseUrl);
        if ($canonicalUrl === '') {
            $canonicalUrl = $officialHomeUrl;
        }

        return [
            'trustedHosts' => $trustedHosts,
            'officialUrl' => $officialHomeUrl,
            'canonicalUrl' => $canonicalUrl,
        ];
    }

    private function rebaseUrlToOfficialOrigin(string $candidateUrl, string $officialBaseUrl): string
    {
        $cleanCandidate = trim($candidateUrl);
        $cleanBase = rtrim(trim($officialBaseUrl), '/');
        if ($cleanCandidate === '' || $cleanBase === '') {
            return $cleanCandidate;
        }

        $baseParts = parse_url($cleanBase);
        $candParts = parse_url($cleanCandidate);
        if (!is_array($baseParts) || empty($baseParts['scheme']) || empty($baseParts['host'])) {
            return $cleanCandidate;
        }

        $origin = strtolower((string) $baseParts['scheme']) . '://' . (string) $baseParts['host'];
        if (!empty($baseParts['port'])) {
            $origin .= ':' . (int) $baseParts['port'];
        }

        $path = is_array($candParts) ? (string) ($candParts['path'] ?? '') : '';
        if ($path === '' && !str_starts_with($cleanCandidate, 'http')) {
            $path = '/' . ltrim($cleanCandidate, '/');
        }

        return $origin . $path;
    }

    private function isFrontendTemplate(string $template): bool
    {
        return str_starts_with($template, 'frontend/')
            || str_contains($template, 'staticPages')
            || str_ends_with($template, 'content.tpl');
    }

    private function isStatisticsRequest($request, $templateMgr): bool
    {
        $requestedPage = strtolower((string) $request->getRequestedPage());
        if (in_array($requestedPage, ['statistics', 'statistik', 'metrics'], true)) {
            return true;
        }

        $requestPath = strtolower((string) $request->getRequestPath());
        if (preg_match('#/(statistics|statistik|metrics)(/|$)#', $requestPath)) {
            return true;
        }

        $content = (string) ($templateMgr->getTemplateVars('content') ?? '');
        return str_contains($content, 'kisi-journal-stats-page');
    }

    private function buildHeroOptions(): array
    {
        $scope = trim((string) $this->getOption('heroScopeText'));
        if ($scope === '') {
            $scope = 'Every Result Matters to Enhance Our Perspective, Policy, and Practice in Health, Medicine, and Biomedicine.';
        }

        $primaryCta = trim((string) $this->getOption('heroPrimaryCtaLabel')) ?: 'Submit your research';
        $secondaryCta = trim((string) $this->getOption('heroSecondaryCtaLabel')) ?: 'Explore all articles';

        return [
            'scopeText' => $scope,
            'primaryCtaLabel' => $primaryCta,
            'secondaryCtaLabel' => $secondaryCta,
            'acceptanceRate' => trim((string) $this->getOption('heroAcceptanceRate')),
            'firstDecisionDays' => trim((string) $this->getOption('heroFirstDecisionDays')),
            'acceptDays' => trim((string) $this->getOption('heroAcceptDays')),
        ];
    }

    /**
     * Build the 3-group Role-Based Segmented Tab Showcase ("Authors", "Editors and reviewers", "Collaborators")
     * pulled directly from OJS Static Pages (`static_pages` + `static_page_settings`), with clean starter fallback cards
     * until each static page is authored.
     */
    private function buildHomepageRoleHubGroups($request, string $contextPath, int $contextId, $context, array $urls): array
    {
        $locale = '';
        if (class_exists(\PKP\facades\Locale::class) && method_exists(\PKP\facades\Locale::class, 'getLocale')) {
            try {
                $locale = (string) \PKP\facades\Locale::getLocale();
            } catch (\Throwable $e) {
                $locale = '';
            }
        }
        if ($locale === '' && $context && method_exists($context, 'getPrimaryLocale')) {
            $locale = (string) $context->getPrimaryLocale();
        }

        $authorsSlug = trim((string) $this->getOption('roleHubAuthorsPagePath')) ?: 'authors';
        $editorsSlug = trim((string) $this->getOption('roleHubEditorsPagePath')) ?: 'editors-and-reviewers';
        $collabSlug = trim((string) $this->getOption('roleHubCollaboratorsPagePath')) ?: 'collaborators';

        $specs = [
            [
                'key' => 'authors',
                'label' => 'Authors',
                'slug' => $authorsSlug,
                'aliases' => [$authorsSlug, 'authors', 'for-authors'],
            ],
            [
                'key' => 'editors',
                'label' => 'Editors and reviewers',
                'slug' => $editorsSlug,
                'aliases' => [$editorsSlug, 'editors-and-reviewers', 'editors-reviewers', 'editors', 'reviewers'],
            ],
            [
                'key' => 'collaborators',
                'label' => 'Collaborators',
                'slug' => $collabSlug,
                'aliases' => [$collabSlug, 'collaborators', 'for-collaborators', 'partners'],
            ],
        ];

        $groups = [];
        foreach ($specs as $spec) {
            $rawPage = $this->loadStaticPageContentByPaths($contextId, $spec['aliases'], $locale);
            $cards = $rawPage !== null ? $this->parseRoleHubCardsFromHtml((string) ($rawPage['content'] ?? '')) : [];
            $fromStatic = !empty($cards);
            if (!$fromStatic) {
                $cards = $this->buildStarterRoleCards($spec['key'], $request, $contextPath, $urls);
            }
            $groups[] = [
                'key' => $spec['key'],
                'label' => $spec['label'],
                'slug' => $rawPage['path'] ?? $spec['slug'],
                'fromStaticPage' => $fromStatic,
                'cards' => $cards,
            ];
        }

        return $groups;
    }

    private function loadStaticPageContentByPaths(int $contextId, array $candidatePaths, string $preferredLocale): ?array
    {
        try {
            if (!Schema::hasTable('static_pages') || !Schema::hasTable('static_page_settings')) {
                return null;
            }
            $cleanPaths = [];
            foreach ($candidatePaths as $p) {
                $trimmed = strtolower(trim((string) $p, "/ \t\n\r"));
                if ($trimmed !== '' && !in_array($trimmed, $cleanPaths, true)) {
                    $cleanPaths[] = $trimmed;
                }
            }
            if (empty($cleanPaths)) {
                return null;
            }

            $pages = DB::table('static_pages')
                ->where('context_id', $contextId)
                ->select(['static_page_id', 'path'])
                ->get();

            $matchedRow = null;
            foreach ($cleanPaths as $candPath) {
                foreach ($pages as $pg) {
                    $dbPath = strtolower(trim((string) ($pg->path ?? ''), "/ \t\n\r"));
                    if ($dbPath === $candPath) {
                        $matchedRow = $pg;
                        break 2;
                    }
                }
            }
            if (!$matchedRow) {
                return null;
            }

            $settingsRows = DB::table('static_page_settings')
                ->where('static_page_id', (int) $matchedRow->static_page_id)
                ->whereIn('setting_name', ['title', 'content'])
                ->get();

            $byLocale = [];
            foreach ($settingsRows as $sr) {
                $loc = (string) ($sr->locale ?? '');
                $name = (string) ($sr->setting_name ?? '');
                $val = (string) ($sr->setting_value ?? '');
                if (!isset($byLocale[$loc])) {
                    $byLocale[$loc] = ['title' => '', 'content' => ''];
                }
                if ($name === 'title' || $name === 'content') {
                    $byLocale[$loc][$name] = $val;
                }
            }

            $localeOrder = array_values(array_unique(array_filter([
                $preferredLocale,
                str_contains($preferredLocale, '_') ? substr($preferredLocale, 0, 2) : ($preferredLocale . '_' . strtoupper($preferredLocale)),
                'en',
                'en_US',
                'id',
                'id_ID',
                '',
            ], static fn ($v) => $v !== null)));

            $chosen = null;
            foreach ($localeOrder as $locKey) {
                if (isset($byLocale[$locKey]) && trim((string) $byLocale[$locKey]['content']) !== '') {
                    $chosen = $byLocale[$locKey];
                    break;
                }
            }
            if ($chosen === null) {
                foreach ($byLocale as $entry) {
                    if (trim((string) ($entry['content'] ?? '')) !== '') {
                        $chosen = $entry;
                        break;
                    }
                }
            }
            if ($chosen === null) {
                return null;
            }

            return [
                'path' => (string) ($matchedRow->path ?? ''),
                'title' => (string) ($chosen['title'] ?? ''),
                'content' => (string) ($chosen['content'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Parse an OJS Static Page HTML body into clean stacked showcase cards:
     * supports (1) explicit `.cardHomepage`/`.kisi-role-card`/`.cardEditor` blocks,
     * (2) TinyMCE HTML tables (1 card per row or 1 card per structured cell), and
     * (3) standard TinyMCE editorial blocks (`<img>` + `<h2>/<h3>/<h4>` + `<p>`).
     *
     * @return array<int, array{title: string, description: string, image: string, imageAlt: string, url: string, accent: string}>
     */
    private function parseRoleHubCardsFromHtml(string $html): array
    {
        $trimmed = trim($html);
        if ($trimmed === '') {
            return [];
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prevErr = libxml_use_internal_errors(true);
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $trimmed . '</body></html>';
        @$dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErr);

        $xpath = new \DOMXPath($dom);
        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) {
            return [];
        }

        $accents = ['coral', 'blue', 'teal', 'amber', 'indigo'];
        $normalizeText = static function (string $txt): string {
            $txt = html_entity_decode($txt, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return trim((string) preg_replace('/\s+/u', ' ', $txt));
        };

        $extractFirstImg = function (\DOMNode $root) use ($xpath): array {
            $img = $xpath->query('.//img', $root)->item(0);
            if ($img instanceof \DOMElement) {
                $src = $this->sanitizeCardMediaUrl((string) $img->getAttribute('src'));
                if ($src !== '') {
                    return [$src, trim((string) $img->getAttribute('alt'))];
                }
            }
            return ['', ''];
        };

        $extractFirstLink = function (\DOMNode $root) use ($xpath): string {
            $a = $xpath->query('.//a[@href]', $root)->item(0);
            if ($a instanceof \DOMElement) {
                return $this->sanitizeCardHref((string) $a->getAttribute('href'));
            }
            return '';
        };

        // Pattern 1: Explicit semantic card divs (e.g. .kisi-role-card / .cardHomepage / .cardEditor)
        $explicitNodes = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " kisi-role-card ") or contains(concat(" ", normalize-space(@class), " "), " cardHomepage ") or contains(concat(" ", normalize-space(@class), " "), " cardEditor ")]');
        if ($explicitNodes && $explicitNodes->length > 0) {
            $cards = [];
            foreach ($explicitNodes as $cNode) {
                if (!($cNode instanceof \DOMElement)) {
                    continue;
                }
                [$imgSrc, $imgAlt] = $extractFirstImg($cNode);
                $url = $cNode->tagName === 'a' ? $this->sanitizeCardHref((string) $cNode->getAttribute('href')) : $extractFirstLink($cNode);
                $titleNode = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//*[contains(@class, "title") or contains(@class, "name")]', $cNode)->item(0);
                $title = $titleNode ? $normalizeText($titleNode->textContent) : '';
                $descParts = [];
                foreach ($xpath->query('.//p | .//*[contains(@class, "desc") or contains(@class, "text")]', $cNode) as $pEl) {
                    $pt = $normalizeText($pEl->textContent);
                    if ($pt !== '' && $pt !== $title) {
                        $descParts[] = $pt;
                    }
                }
                $desc = implode(' ', array_unique($descParts));
                if ($title !== '' || $desc !== '') {
                    $cards[] = [
                        'title' => $title !== '' ? $title : 'Featured Resource',
                        'description' => $desc,
                        'image' => $imgSrc,
                        'imageAlt' => $imgAlt !== '' ? $imgAlt : $title,
                        'url' => $url,
                        'accent' => $accents[count($cards) % count($accents)],
                    ];
                }
            }
            if (!empty($cards)) {
                return $cards;
            }
        }

        // Flatten single outer container wrapper if all content lives inside one <div>/<section>
        $nodes = [];
        foreach ($body->childNodes as $ch) {
            if ($ch instanceof \DOMElement) {
                $nodes[] = $ch;
            }
        }
        while (count($nodes) === 1 && in_array(strtolower($nodes[0]->tagName), ['div', 'section', 'article', 'main'], true)) {
            $inner = [];
            foreach ($nodes[0]->childNodes as $sub) {
                if ($sub instanceof \DOMElement) {
                    $inner[] = $sub;
                }
            }
            if (empty($inner)) {
                break;
            }
            $nodes = $inner;
        }

        // Pattern 2: Table-structured cards in TinyMCE
        foreach ($nodes as $n) {
            if (strtolower($n->tagName) === 'table') {
                $tableCards = [];
                foreach ($xpath->query('.//tr', $n) as $tr) {
                    if (!($tr instanceof \DOMElement)) {
                        continue;
                    }
                    $cells = [];
                    foreach ($xpath->query('./td | ./th', $tr) as $cell) {
                        if ($cell instanceof \DOMElement) {
                            $cells[] = $cell;
                        }
                    }
                    if (empty($cells)) {
                        continue;
                    }
                    // Multi-column card-per-cell layout (when cells themselves contain heading/bold + text)
                    $multiCardRow = count($cells) >= 2 && $xpath->query('.//h2 | .//h3 | .//h4 | .//p', $cells[0])->length >= 2;
                    if ($multiCardRow) {
                        foreach ($cells as $cellEl) {
                            [$cImg, $cAlt] = $extractFirstImg($cellEl);
                            $cHref = $extractFirstLink($cellEl);
                            $hNode = $xpath->query('.//h2 | .//h3 | .//h4 | .//strong | .//a', $cellEl)->item(0);
                            $cTitle = $hNode ? $normalizeText($hNode->textContent) : '';
                            $fullText = $normalizeText($cellEl->textContent);
                            $cDesc = ($cTitle !== '' && str_starts_with($fullText, $cTitle))
                                ? trim(substr($fullText, strlen($cTitle)))
                                : $fullText;
                            if ($cTitle !== '' || $cDesc !== '') {
                                $tableCards[] = [
                                    'title' => $cTitle,
                                    'description' => $cDesc,
                                    'image' => $cImg,
                                    'imageAlt' => $cAlt !== '' ? $cAlt : $cTitle,
                                    'url' => $cHref,
                                    'accent' => $accents[count($tableCards) % count($accents)],
                                ];
                            }
                        }
                        continue;
                    }

                    // Card-per-row layout (columns hold [image, title, description, optional link])
                    if ($tr->getElementsByTagName('td')->length === 0) {
                        continue;
                    }
                    [$rImg, $rAlt] = $extractFirstImg($tr);
                    $rHref = $extractFirstLink($tr);
                    $hEl = $xpath->query('.//h2 | .//h3 | .//h4 | .//strong | .//a', $tr)->item(0);
                    $rTitle = $hEl ? $normalizeText($hEl->textContent) : '';
                    $texts = [];
                    foreach ($cells as $cellEl) {
                        $ct = $normalizeText($cellEl->textContent);
                        if ($ct !== '') {
                            $texts[] = $ct;
                        }
                    }
                    $joined = implode(' ', $texts);
                    if ($rTitle === '' && !empty($texts)) {
                        $rTitle = $texts[0];
                        $rDesc = implode(' ', array_slice($texts, 1));
                    } else {
                        $rDesc = $joined;
                        if ($rTitle !== '') {
                            $pos = mb_strpos($rDesc, $rTitle, 0, 'UTF-8');
                            if ($pos !== false) {
                                $rDesc = trim(mb_substr($rDesc, 0, $pos, 'UTF-8') . ' ' . mb_substr($rDesc, $pos + mb_strlen($rTitle, 'UTF-8'), null, 'UTF-8'));
                            }
                        }
                    }
                    if ($rTitle !== '' || $rDesc !== '') {
                        $tableCards[] = [
                            'title' => $rTitle,
                            'description' => $rDesc,
                            'image' => $rImg,
                            'imageAlt' => $rAlt !== '' ? $rAlt : $rTitle,
                            'url' => $rHref,
                            'accent' => $accents[count($tableCards) % count($accents)],
                        ];
                    }
                }
                if (!empty($tableCards)) {
                    return $tableCards;
                }
            }
        }

        // Pattern 3: Sequential TinyMCE flow (<img> + <h2>/<h3>/<h4> + <p>/<ul>/<ol>, optional <hr> dividers)
        $cards = [];
        $current = null;
        $pendingImg = '';
        $pendingAlt = '';
        $pendingHref = '';

        $flushCurrent = static function () use (&$cards, &$current, $accents): void {
            if ($current !== null && ($current['title'] !== '' || trim((string) $current['description']) !== '' || $current['image'] !== '')) {
                $current['description'] = trim((string) $current['description']);
                $current['accent'] = $accents[count($cards) % count($accents)];
                $cards[] = $current;
            }
            $current = null;
        };

        foreach ($nodes as $el) {
            $tag = strtolower($el->tagName);
            if ($tag === 'hr') {
                $flushCurrent();
                continue;
            }

            $plain = $normalizeText($el->textContent);
            [$elImg, $elAlt] = $extractFirstImg($el);
            $elHref = $extractFirstLink($el);
            $isHeading = in_array($tag, ['h1', 'h2', 'h3', 'h4'], true);
            $isMediaOnly = !$isHeading && $elImg !== '' && mb_strlen($plain, 'UTF-8') <= 3;

            if ($isMediaOnly) {
                if ($current !== null && $current['image'] === '' && $current['description'] === '') {
                    $current['image'] = $elImg;
                    $current['imageAlt'] = $elAlt !== '' ? $elAlt : $current['title'];
                    if ($current['url'] === '' && $elHref !== '') {
                        $current['url'] = $elHref;
                    }
                } else {
                    $pendingImg = $elImg;
                    $pendingAlt = $elAlt;
                    $pendingHref = $elHref;
                }
                continue;
            }

            if ($isHeading && $plain !== '') {
                $flushCurrent();
                $current = [
                    'title' => $plain,
                    'description' => '',
                    'image' => $pendingImg,
                    'imageAlt' => $pendingAlt !== '' ? $pendingAlt : $plain,
                    'url' => $elHref !== '' ? $elHref : $pendingHref,
                    'accent' => 'coral',
                ];
                $pendingImg = '';
                $pendingAlt = '';
                $pendingHref = '';
                continue;
            }

            // Bullet list items without headings fallback
            if ($current === null && ($tag === 'ul' || $tag === 'ol')) {
                foreach ($xpath->query('./li', $el) as $liEl) {
                    if (!($liEl instanceof \DOMElement)) {
                        continue;
                    }
                    [$liImg, $liAlt] = $extractFirstImg($liEl);
                    $liHref = $extractFirstLink($liEl);
                    $liLead = $xpath->query('./strong | ./b | ./a | ./h3 | ./h4', $liEl)->item(0);
                    $liTitle = $liLead ? $normalizeText($liLead->textContent) : '';
                    $liFull = $normalizeText($liEl->textContent);
                    $liDesc = ($liTitle !== '' && str_starts_with($liFull, $liTitle))
                        ? ltrim(trim(substr($liFull, strlen($liTitle))), ":-–— \t")
                        : $liFull;
                    if ($liTitle !== '' || $liDesc !== '') {
                        $cards[] = [
                            'title' => $liTitle !== '' ? $liTitle : $liDesc,
                            'description' => $liTitle !== '' ? $liDesc : '',
                            'image' => $liImg,
                            'imageAlt' => $liAlt !== '' ? $liAlt : $liTitle,
                            'url' => $liHref,
                            'accent' => $accents[count($cards) % count($accents)],
                        ];
                    }
                }
                continue;
            }

            if ($plain === '' && $elImg === '') {
                continue;
            }

            if ($current === null) {
                $leadEl = $xpath->query('.//strong | .//b | .//a', $el)->item(0);
                $leadTitle = $leadEl ? $normalizeText($leadEl->textContent) : '';
                $descTxt = ($leadTitle !== '' && str_starts_with($plain, $leadTitle) && mb_strlen($plain, 'UTF-8') > mb_strlen($leadTitle, 'UTF-8') + 8)
                    ? ltrim(trim(substr($plain, strlen($leadTitle))), ":-–— \t")
                    : $plain;
                $current = [
                    'title' => $leadTitle !== '' ? $leadTitle : 'Featured Information',
                    'description' => $descTxt,
                    'image' => $pendingImg !== '' ? $pendingImg : $elImg,
                    'imageAlt' => $pendingAlt !== '' ? $pendingAlt : ($elAlt !== '' ? $elAlt : $leadTitle),
                    'url' => $elHref !== '' ? $elHref : $pendingHref,
                    'accent' => 'coral',
                ];
                $pendingImg = '';
                $pendingAlt = '';
                $pendingHref = '';
                $flushCurrent();
            } else {
                if ($current['image'] === '' && $elImg !== '') {
                    $current['image'] = $elImg;
                    $current['imageAlt'] = $elAlt !== '' ? $elAlt : $current['title'];
                }
                if ($current['url'] === '' && $elHref !== '') {
                    $current['url'] = $elHref;
                }
                if ($plain !== '') {
                    $current['description'] = trim($current['description'] . ' ' . $plain);
                }
            }
        }
        $flushCurrent();

        return $cards;
    }

    private function buildStarterRoleCards(string $roleKey, $request, string $contextPath, array $urls): array
    {
        $dispatcher = Application::get()->getDispatcher();
        $submissionsUrl = (string) $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'about', 'submissions');
        $guidelinesUrl = $submissionsUrl . '#authorGuidelines';
        $contactUrl = (string) $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'about', 'contact');
        $aboutUrl = (string) $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'about');
        $archiveUrl = (string) ($urls['archive'] ?? '');
        $sdgUrl = (string) ($urls['sdgCategory'] ?? '');
        $mastheadUrl = (string) ($urls['editorialTeam'] ?? '');
        $statsUrl = (string) ($urls['statistics'] ?? '');
        $typesetterStudioUrl = (string) $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'kisiTypesetter', 'studio');
        $typesetterEntryUrl = $typesetterStudioUrl;
        if (!$request->getUser()) {
            $studioPath = (string) parse_url($typesetterStudioUrl, PHP_URL_PATH);
            $studioQuery = (string) parse_url($typesetterStudioUrl, PHP_URL_QUERY);
            $studioSource = $studioPath . ($studioQuery !== '' ? ('?' . $studioQuery) : '');
            if ($studioSource !== '' && preg_match('#^/\w#', $studioSource) === 1) {
                $typesetterEntryUrl = (string) $dispatcher->url(
                    $request,
                    PKPApplication::ROUTE_PAGE,
                    $contextPath,
                    'login',
                    null,
                    null,
                    ['source' => $studioSource]
                );
            }
        }

        if ($roleKey === 'editors') {
            return [
                ['title' => 'Editorial masthead', 'description' => 'Meet the editors, medical specialists, and international reviewers safeguarding rigorous health research.', 'image' => '', 'imageAlt' => '', 'url' => $mastheadUrl, 'accent' => 'teal'],
                ['title' => 'Peer review workflow', 'description' => 'Transparent editorial triage, ethical screening, and constructive double-blind evaluation for clinical validity.', 'image' => '', 'imageAlt' => '', 'url' => $aboutUrl, 'accent' => 'blue'],
                ['title' => 'Journal policies', 'description' => 'COPE-aligned publication ethics, plagiarism screening, and open science editorial standards.', 'image' => '', 'imageAlt' => '', 'url' => $submissionsUrl, 'accent' => 'coral'],
                ['title' => 'Live readership impact', 'description' => 'Inspect COUNTER R5 article views, PDF downloads, and global researcher reach across issues.', 'image' => '', 'imageAlt' => '', 'url' => $statsUrl, 'accent' => 'amber'],
                ['title' => 'Kisi Typesetter Studio', 'description' => 'Direct sign-in to the DOCX layout, JATS XML, and galley studio for layout and production editors.', 'image' => '', 'imageAlt' => '', 'url' => $typesetterEntryUrl, 'accent' => 'indigo'],
            ];
        }

        if ($roleKey === 'collaborators') {
            return [
                ['title' => 'SDG Publishers Compact', 'description' => 'Advancing health, medicine, and biomedicine research aligned with UN Sustainable Development Goals.', 'image' => '', 'imageAlt' => '', 'url' => $sdgUrl, 'accent' => 'amber'],
                ['title' => 'Institutional partnerships', 'description' => 'Collaborate with Kisi Berkelanjutan on thematic health collections, symposia, and evidence synthesis.', 'image' => '', 'imageAlt' => '', 'url' => $contactUrl, 'accent' => 'blue'],
                ['title' => 'Open access indexing', 'description' => 'CC BY-SA 4.0 licensing, DOI minting, and structured JATS XML metadata built for discovery.', 'image' => '', 'imageAlt' => '', 'url' => $aboutUrl, 'accent' => 'teal'],
                ['title' => 'Citation & reach analytics', 'description' => 'Real-time journal statistics highlighting geographic readership and multi-institutional collaboration.', 'image' => '', 'imageAlt' => '', 'url' => $statsUrl, 'accent' => 'indigo'],
                ['title' => 'Editorial correspondence', 'description' => 'Connect directly with our managing editorial office for partnerships and special topic proposals.', 'image' => '', 'imageAlt' => '', 'url' => $contactUrl, 'accent' => 'coral'],
            ];
        }

        return [
            ['title' => 'Submit your research', 'description' => 'Ready to publish? Start your manuscript submission and share your health findings with our global readership.', 'image' => '', 'imageAlt' => '', 'url' => $submissionsUrl, 'accent' => 'coral'],
            ['title' => 'Author guidelines', 'description' => 'Review formatting templates, Vancouver references, ethical approvals, and reporting checklists before submission.', 'image' => '', 'imageAlt' => '', 'url' => $guidelinesUrl, 'accent' => 'blue'],
            ['title' => 'Explore all issues', 'description' => 'Read recent volumes covering clinical practice, epidemiology, nursing, midwifery, nutrition, and biomedicine.', 'image' => '', 'imageAlt' => '', 'url' => $archiveUrl, 'accent' => 'teal'],
            ['title' => 'SDG health collections', 'description' => 'Discover peer-reviewed articles mapped directly to Sustainable Development Goals targets in health.', 'image' => '', 'imageAlt' => '', 'url' => $sdgUrl, 'accent' => 'amber'],
            ['title' => 'Journal impact metrics', 'description' => 'Explore readership statistics, publication turnaround indicators, and geographic audience insights.', 'image' => '', 'imageAlt' => '', 'url' => $statsUrl, 'accent' => 'indigo'],
        ];
    }

    private function sanitizeCardHref(string $href): string
    {
        $clean = trim($href);
        if ($clean === '') {
            return '';
        }
        if (str_starts_with($clean, '/') || str_starts_with($clean, '#')) {
            return $clean;
        }
        if (preg_match('#^https?://#i', $clean)) {
            return $clean;
        }
        return '';
    }

    private function sanitizeCardMediaUrl(string $src): string
    {
        $clean = trim($src);
        if ($clean === '') {
            return '';
        }
        if (str_starts_with($clean, '/') || preg_match('#^https?://#i', $clean)) {
            return $clean;
        }
        if (preg_match('#^data:image/(?:png|jpeg|jpg|webp|gif);base64,[a-zA-Z0-9+/=]+$#', $clean)) {
            return $clean;
        }
        return '';
    }

    private function getCachedData(string $key, callable $callback, int $ttl = self::STATS_CACHE_TTL): array
    {
        try {
            return Cache::remember($key, $ttl, $callback);
        } catch (\Throwable $e) {
            return $callback();
        }
    }

    private function computeHomeStats($request, string $contextPath, int $contextId): array
    {
        $dispatcher = Application::get()->getDispatcher();
        $submissions = $this->getCachedPublishedSubmissions($contextId);
        $issueTitlesById = $this->getPublishedIssueTitles($contextId);

        $researchersCount = $this->countUniquePublishedAuthors($contextId);
        $sdgArticlesCount = $this->countSdgPublishedArticles($contextId, $submissions);

        $allTimeTotals = $this->getCachedAllTimeMetrics($contextId);
        $grandViews = 0;
        $grandDownloads = 0;
        foreach ($submissions as $subId => $meta) {
            $m = $allTimeTotals[$subId] ?? ['views' => 0, 'downloads' => 0];
            $grandViews += $m['views'];
            $grandDownloads += $m['downloads'];
        }

        $monthStart = date('Y-m-01');
        $today = date('Y-m-d');
        $periodLabel = date('F Y');
        $periodMetrics = $this->fetchSubmissionMetricsMap($contextId, $monthStart, $today);

        if ($this->sumMetricsMap($periodMetrics) === 0) {
            $last30Start = date('Y-m-d', strtotime('-29 days'));
            $periodMetrics = $this->fetchSubmissionMetricsMap($contextId, $last30Start, $today);
            $periodLabel = 'Last 30 Days';
        }
        if ($this->sumMetricsMap($periodMetrics) === 0) {
            $periodMetrics = $allTimeTotals;
            $periodLabel = 'All-Time Top Read';
        }

        $ranked = [];
        foreach ($submissions as $subId => $meta) {
            $pm = $periodMetrics[$subId] ?? ['views' => 0, 'downloads' => 0];
            $am = $allTimeTotals[$subId] ?? ['views' => 0, 'downloads' => 0];
            $periodTotal = $pm['views'] + $pm['downloads'];
            $allTimeTotal = $am['views'] + $am['downloads'];
            if ($periodTotal === 0 && $allTimeTotal === 0) {
                continue;
            }
            $ranked[] = [
                'id' => $subId,
                'title' => $meta['title'],
                'url' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'article', 'view', [$meta['bestId']]),
                'issueTitle' => $issueTitlesById[$meta['issueId']] ?? 'Published Issue',
                'periodViews' => $pm['views'],
                'periodDownloads' => $pm['downloads'],
                'periodTotal' => $periodTotal,
                'allTimeTotal' => $allTimeTotal,
            ];
        }

        usort($ranked, static function (array $a, array $b): int {
            return ($b['periodTotal'] <=> $a['periodTotal']) ?: ($b['allTimeTotal'] <=> $a['allTimeTotal']);
        });

        return [
            'researchersCount' => $researchersCount,
            'combinedImpact' => $grandViews + $grandDownloads,
            'sdgArticlesCount' => $sdgArticlesCount,
            'periodLabel' => $periodLabel,
            'monthlyTop5' => array_slice($ranked, 0, 5),
        ];
    }

    private function computeFullStatistics($request, string $contextPath, int $contextId): array
    {
        $dispatcher = Application::get()->getDispatcher();
        $submissions = $this->getCachedPublishedSubmissions($contextId);
        $issues = $this->getPublishedIssuesData($request, $contextPath, $contextId);

        $allTimeTotals = $this->getCachedAllTimeMetrics($contextId);

        $grandViews = 0;
        $grandDownloads = 0;
        $articlesList = [];
        $issueStats = [];
        foreach ($issues as $issId => $issMeta) {
            $issueStats[$issId] = [
                'id' => $issId,
                'title' => $issMeta['title'],
                'url' => $issMeta['url'],
                'articleCount' => 0,
                'views' => 0,
                'downloads' => 0,
            ];
        }

        foreach ($submissions as $subId => $meta) {
            $m = $allTimeTotals[$subId] ?? ['views' => 0, 'downloads' => 0];
            $grandViews += $m['views'];
            $grandDownloads += $m['downloads'];

            $issId = $meta['issueId'];
            if (isset($issueStats[$issId])) {
                $issueStats[$issId]['articleCount']++;
                $issueStats[$issId]['views'] += $m['views'];
                $issueStats[$issId]['downloads'] += $m['downloads'];
            }

            $articlesList[] = [
                'id' => $subId,
                'title' => $meta['title'],
                'url' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'article', 'view', [$meta['bestId']]),
                'issueTitle' => $issueStats[$issId]['title'] ?? 'Published Issue',
                'views' => $m['views'],
                'downloads' => $m['downloads'],
                'total' => $m['views'] + $m['downloads'],
            ];
        }

        usort($articlesList, static function (array $a, array $b): int {
            return ($b['views'] <=> $a['views']) ?: ($b['downloads'] <=> $a['downloads']);
        });

        $validIssues = array_values(array_filter($issueStats, static fn (array $iss): bool => $iss['articleCount'] > 0));
        $articlesCount = count($submissions);
        $combinedImpact = $grandViews + $grandDownloads;
        $contextViews = $this->fetchContextTotalViews($contextId);
        $totalTraffic = $contextViews + $combinedImpact;
        $avgViews = $articlesCount > 0 ? (int) round($grandViews / $articlesCount) : 0;
        $conversionRate = $grandViews > 0 ? number_format(($grandDownloads / $grandViews) * 100, 1) : '0.0';

        return [
            'totalSiteTraffic' => $totalTraffic,
            'contextHomepageViews' => $contextViews,
            'totalAbstractViews' => $grandViews,
            'totalDownloads' => $grandDownloads,
            'combinedImpact' => $combinedImpact,
            'issuesCount' => count($validIssues),
            'articlesCount' => $articlesCount,
            'avgViews' => $avgViews,
            'conversionRate' => $conversionRate,
            'dailySeries30' => $this->fetchRealDailySeries30($contextId),
            'topCountries' => $this->fetchRealTopCountries($contextId),
            'issuesBreakdown' => $validIssues,
            'topArticles10' => array_slice($articlesList, 0, 10),
        ];
    }

    private function computeArticlePageData($request, string $contextPath, int $contextId, $templateMgr): array
    {
        $article = $templateMgr->getTemplateVars('article');
        $publication = $templateMgr->getTemplateVars('publication') ?: $templateMgr->getTemplateVars('currentPublication');
        $dispatcher = Application::get()->getDispatcher();

        $views = 0;
        $downloads = 0;
        $xmlDependentImages = [];
        $galleyMeta = [];
        $sdgNumbers = [];
        $resolvedRefs = null;
        $resolveRefsUrl = '';

        if (!$article && $publication && method_exists($publication, 'getData')) {
            $fallbackSubId = (int) $publication->getData('submissionId');
            if ($fallbackSubId > 0) {
                try {
                    $article = \APP\facades\Repo::submission()->get($fallbackSubId);
                } catch (\Throwable $e) {
                    $article = null;
                }
            }
        }

        if ($article) {
            $submissionId = (int) $article->getId();
            if (!$publication && method_exists($article, 'getCurrentPublication')) {
                $publication = $article->getCurrentPublication();
            }
            $pubId = ($publication && method_exists($publication, 'getId')) ? (int) $publication->getId() : 0;

            $metrics = $this->getCachedData(
                "kisi_smk_art_metrics_v2_{$contextId}_{$submissionId}",
                fn () => $this->fetchSingleArticleTotalsByType($submissionId, $contextId, $templateMgr),
                self::ARTICLE_METRICS_CACHE_TTL
            );
            $views = $metrics['views'];
            $downloads = $metrics['downloads'];

            if ($publication) {
                $bestId = $article->getBestId();
                $protocol = strtolower((string) $request->getProtocol()) === 'https' ? 'https' : 'http';
                $stateSig = $this->getSubmissionsStateSignature($contextId);
                $metaCached = $this->getCachedData(
                    "kisi_smk_art_meta_v5_{$contextId}_{$submissionId}_{$pubId}_{$protocol}_{$stateSig}",
                    function () use ($request, $dispatcher, $contextPath, $bestId, $publication): array {
                        $galleyMeta = [];
                        $xmlDependentImages = [];
                        $galleys = $publication->getData('galleys') ?? [];
                        foreach ($galleys as $galley) {
                            $subFileId = (int) ($galley->getData('submissionFileId') ?: $galley->getData('fileId'));
                            $label = (string) $galley->getGalleyLabel();
                            $galleyBestId = (string) $galley->getBestGalleyId();

                            $galleyMeta[] = [
                                'galleyId' => $galleyBestId,
                                'numericGalleyId' => (string) $galley->getId(),
                                'fileId' => (string) $subFileId,
                                'label' => $label,
                            ];

                            if ($subFileId > 0 && preg_match('/\b(xml|jats)\b/i', trim($label))) {
                                $xmlDependentImages = $this->resolveDependentImagesMap(
                                    $request,
                                    $dispatcher,
                                    $contextPath,
                                    $bestId,
                                    $galleyBestId,
                                    $subFileId
                                );
                            }
                        }

                        return [
                            'galleyMeta' => $galleyMeta,
                            'xmlDependentImages' => $xmlDependentImages,
                            'sdgNumbers' => $this->extractPublicationSdgs($publication),
                        ];
                    },
                    self::ARTICLE_META_CACHE_TTL
                );

                $galleyMeta = $metaCached['galleyMeta'] ?? [];
                $xmlDependentImages = $metaCached['xmlDependentImages'] ?? [];
                $sdgNumbers = $metaCached['sdgNumbers'] ?? [];

                $rawCitations = $this->extractPublicationRawCitations($publication, $templateMgr);
                if (!empty($rawCitations)) {
                    $refCacheKey = "kisi_smk_refs_v2_{$contextId}_{$submissionId}_" . md5(implode("\n", $rawCitations));
                    if ((string) $request->getUserVar('kisiResolveRefs') === '1') {
                        $resolved = $this->getCachedData(
                            $refCacheKey,
                            fn () => $this->resolveCitationsBatch($rawCitations),
                            self::REF_LINKS_CACHE_TTL
                        );
                        while (ob_get_level() > 0) {
                            @ob_end_clean();
                        }
                        if (!headers_sent()) {
                            header('Content-Type: application/json; charset=utf-8', true);
                            header('Cache-Control: public, max-age=3600', true);
                        }
                        echo json_encode(['references' => $resolved], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"references":[]}';
                        exit;
                    }

                    try {
                        $cachedRefs = Cache::get($refCacheKey);
                        if (is_array($cachedRefs)) {
                            $resolvedRefs = $cachedRefs;
                        }
                    } catch (\Throwable $e) {
                        $resolvedRefs = null;
                    }

                    if ($resolvedRefs === null) {
                        $resolveRefsUrl = $dispatcher->url(
                            $request,
                            PKPApplication::ROUTE_PAGE,
                            $contextPath,
                            'article',
                            'view',
                            [$bestId],
                            ['kisiResolveRefs' => '1']
                        );
                    }
                }
            }
        }

        return [
            'metrics' => [
                'views' => $views,
                'downloads' => $downloads,
            ],
            'galleyMeta' => $galleyMeta,
            'xmlDependentImages' => $xmlDependentImages,
            'sdgNumbers' => $sdgNumbers,
            'resolvedRefs' => $resolvedRefs,
            'resolveRefsUrl' => $resolveRefsUrl,
        ];
    }

    private function resolveDependentImagesMap($request, $dispatcher, string $contextPath, $articleBestId, string $galleyBestId, int $xmlSubmissionFileId): array
    {
        $map = [];
        try {
            $depFiles = Repo::submissionFile()
                ->getCollector()
                ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$xmlSubmissionFileId])
                ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
                ->includeDependentFiles()
                ->getMany();

            foreach ($depFiles as $depFile) {
                $name = trim((string) $depFile->getLocalizedData('name'));
                $pathName = trim(basename((string) $depFile->getData('path')));
                $downloadUrl = $dispatcher->url(
                    $request,
                    PKPApplication::ROUTE_PAGE,
                    $contextPath,
                    'article',
                    'download',
                    [$articleBestId, $galleyBestId, (int) $depFile->getId()]
                );

                if ($name !== '') {
                    $map[strtolower($name)] = $downloadUrl;
                    $map[strtolower(basename($name))] = $downloadUrl;
                }
                if ($pathName !== '') {
                    $map[strtolower($pathName)] = $downloadUrl;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $map;
    }

    private function computeCatalogCategorySdgs(int $contextId, $templateMgr): array
    {
        $submissions = $templateMgr->getTemplateVars('publishedSubmissions')
            ?? $templateMgr->getTemplateVars('submissions')
            ?? $templateMgr->getTemplateVars('articles')
            ?? [];

        $entries = [];
        if (is_iterable($submissions)) {
            foreach ($submissions as $submission) {
                if (!is_object($submission) || !method_exists($submission, 'getId')) {
                    continue;
                }
                $subId = (int) $submission->getId();
                $bestId = method_exists($submission, 'getBestId') ? (string) $submission->getBestId() : (string) $subId;
                $publication = method_exists($submission, 'getCurrentPublication')
                    ? $submission->getCurrentPublication()
                    : null;
                $pubId = ($publication && method_exists($publication, 'getId')) ? (int) $publication->getId() : 0;

                if ($subId > 0) {
                    $entries[] = [
                        'subId' => $subId,
                        'bestId' => $bestId,
                        'pubId' => $pubId,
                        'publication' => $publication,
                    ];
                }
            }
        }

        if (empty($entries)) {
            try {
                $category = $templateMgr->getTemplateVars('category');
                $categoryId = (is_object($category) && method_exists($category, 'getId')) ? (int) $category->getId() : 0;
                $query = DB::table('publication_categories as pc')
                    ->join('categories as c', 'c.category_id', '=', 'pc.category_id')
                    ->join('publications as p', 'p.publication_id', '=', 'pc.publication_id')
                    ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
                    ->where('c.context_id', $contextId)
                    ->where('s.context_id', $contextId)
                    ->where('s.status', Submission::STATUS_PUBLISHED)
                    ->whereColumn('s.current_publication_id', 'p.publication_id');

                if ($categoryId > 0) {
                    $query->where('c.category_id', $categoryId);
                } else {
                    $query->where('c.path', 'sdgs');
                }

                $hasUrlPath = Schema::hasColumn('publications', 'url_path');
                $cols = ['s.submission_id', 'p.publication_id'];
                if ($hasUrlPath) {
                    $cols[] = 'p.url_path';
                }
                foreach ($query->select($cols)->get() as $row) {
                    $subId = (int) $row->submission_id;
                    $bestId = ($hasUrlPath && !empty($row->url_path)) ? (string) $row->url_path : (string) $subId;
                    $entries[] = [
                        'subId' => $subId,
                        'bestId' => $bestId,
                        'pubId' => (int) $row->publication_id,
                        'publication' => null,
                    ];
                }
            } catch (\Throwable $e) {
            }
        }

        if (empty($entries)) {
            return [];
        }

        $ids = array_map(static fn (array $e): int => $e['subId'], $entries);
        $stateSig = $this->getSubmissionsStateSignature($contextId);
        $cacheKey = 'kisi_smk_cat_sdgs_v4_' . $contextId . '_' . $stateSig . '_' . md5(implode(',', $ids));

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
        }

        $pubIds = array_values(array_unique(array_filter(array_map(static fn (array $e): int => $e['pubId'], $entries))));
        $textsByPub = $this->fetchPublicationTextsByPubIds($pubIds);

        $result = [];
        foreach ($entries as $entry) {
            $pubId = $entry['pubId'];
            $structuredTexts = $textsByPub[$pubId]['structured'] ?? [];
            $proseTexts = $textsByPub[$pubId]['prose'] ?? [];
            if ($entry['publication'] && method_exists($entry['publication'], 'getLocalizedData')) {
                foreach (['subjects', 'keywords'] as $field) {
                    $this->flattenMixedTexts($entry['publication']->getLocalizedData($field), $structuredTexts);
                }
                $this->flattenMixedTexts($entry['publication']->getLocalizedData('abstract'), $proseTexts);
            }
            $sdgs = $this->extractSdgsFromTexts($structuredTexts, $proseTexts);
            if (!empty($sdgs)) {
                $subKey = (string) $entry['subId'];
                $bestKey = (string) $entry['bestId'];
                $result[$subKey] = $sdgs;
                $result[$bestKey] = $sdgs;
                $result[strtolower($bestKey)] = $sdgs;
            }
        }

        if (!empty($result)) {
            try {
                Cache::put($cacheKey, $result, self::STATS_CACHE_TTL);
            } catch (\Throwable $e) {
            }
        }

        return $result;
    }

    private function computeSdgCatalogData($request, string $contextPath, int $contextId, $templateMgr): ?array
    {
        $category = $templateMgr->getTemplateVars('category');
        $catPath = (is_object($category) && method_exists($category, 'getPath'))
            ? strtolower(trim((string) $category->getPath()))
            : '';
        if ($catPath === '' && preg_match('#/catalog/category/sdgs(?:/|$)#i', (string) $request->getRequestPath())) {
            $catPath = 'sdgs';
        }
        if ($catPath !== 'sdgs') {
            return null;
        }

        $submissions = $this->getCachedPublishedSubmissions($contextId);
        if (empty($submissions)) {
            return null;
        }

        $inCatIds = $this->fetchSdgCategorySubmissionIds($contextId);
        $inCatMap = array_fill_keys($inCatIds, true);
        $allTimeMetrics = $this->getCachedAllTimeMetrics($contextId);
        $dispatcher = Application::get()->getDispatcher();

        $rawPublicDir = trim((string) ($templateMgr->getTemplateVars('publicFilesDir') ?? ''), '/');
        $baseUrl = rtrim((string) $request->getBaseUrl(), '/');
        if ($rawPublicDir === '') {
            $coverBaseDir = $baseUrl . '/public/journals/' . $contextId;
        } elseif (preg_match('#^https?://#i', $rawPublicDir)) {
            $coverBaseDir = $rawPublicDir;
        } else {
            $coverBaseDir = $baseUrl . '/' . $rawPublicDir;
        }

        $pillarCounts = [];
        for ($i = 1; $i <= 17; $i++) {
            $pillarCounts[(string) $i] = 0;
        }

        $articleSdgs = [];
        $unionSubIds = [];
        $extraArticles = [];

        foreach ($submissions as $subId => $meta) {
            $sdgs = is_array($meta['sdgs'] ?? null) ? $meta['sdgs'] : [];
            $inCat = isset($inCatMap[$subId]);
            if (!$inCat && empty($sdgs)) {
                continue;
            }
            $unionSubIds[$subId] = true;
            if (!empty($sdgs)) {
                $bestKey = (string) ($meta['bestId'] ?? $subId);
                $articleSdgs[(string) $subId] = $sdgs;
                $articleSdgs[$bestKey] = $sdgs;
                $articleSdgs[strtolower($bestKey)] = $sdgs;
                foreach ($sdgs as $num) {
                    $numKey = (string) ((int) $num);
                    if (isset($pillarCounts[$numKey])) {
                        $pillarCounts[$numKey]++;
                    }
                }
            }
            if (!$inCat && !empty($sdgs)) {
                $coverUrl = '';
                $uploadName = trim((string) ($meta['coverUploadName'] ?? ''));
                if ($uploadName !== '') {
                    $encoded = ltrim(str_replace('%2F', '/', rawurlencode(ltrim($uploadName, '/'))), '/');
                    $coverUrl = rtrim($coverBaseDir, '/') . '/' . $encoded;
                }
                $m = $allTimeMetrics[$subId] ?? ['views' => 0, 'downloads' => 0];
                $extraArticles[] = [
                    'id' => (int) $subId,
                    'bestId' => (string) ($meta['bestId'] ?? $subId),
                    'title' => (string) ($meta['title'] ?? ('Article #' . $subId)),
                    'url' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'article', 'view', [$meta['bestId']]),
                    'authors' => (string) ($meta['authors'] ?? ''),
                    'pages' => (string) ($meta['pages'] ?? ''),
                    'coverUrl' => $coverUrl,
                    'coverAlt' => (string) ($meta['coverAlt'] ?? ''),
                    'datePublished' => (string) ($meta['datePublished'] ?? ''),
                    'sdgs' => $sdgs,
                    'views' => (int) ($m['views'] ?? 0),
                    'downloads' => (int) ($m['downloads'] ?? 0),
                ];
            }
        }

        usort($extraArticles, static function (array $a, array $b): int {
            return strcmp($b['datePublished'], $a['datePublished']) ?: ($b['id'] <=> $a['id']);
        });

        return [
            'totalArticlesCount' => count($unionSubIds),
            'pillarCounts' => $pillarCounts,
            'articleSdgs' => $articleSdgs,
            'extraArticles' => $extraArticles,
        ];
    }

    private function fetchSubmissionMetricsMap(int $contextId, ?string $dateStart, ?string $dateEnd): array
    {
        $map = [];
        try {
            $statsService = app()->get('publicationStats');
            if (!$statsService) {
                return [];
            }

            $baseArgs = ['contextIds' => [$contextId]];
            if ($dateStart !== null && $dateEnd !== null) {
                $baseArgs['dateStart'] = $dateStart;
                $baseArgs['dateEnd'] = $dateEnd;
            }

            $viewRows = $this->safeStatsCall(fn ($args) => $statsService->getTotals($args), array_merge($baseArgs, [
                'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION],
            ]));

            foreach ($viewRows as $row) {
                $subId = (int) ($row->submission_id ?? 0);
                if ($subId > 0) {
                    $map[$subId] = [
                        'views' => (int) ($row->metric ?? 0),
                        'downloads' => 0,
                    ];
                }
            }

            $dlRows = $this->safeStatsCall(fn ($args) => $statsService->getTotals($args), array_merge($baseArgs, [
                'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION_FILE],
            ]));

            foreach ($dlRows as $row) {
                $subId = (int) ($row->submission_id ?? 0);
                if ($subId > 0) {
                    if (!isset($map[$subId])) {
                        $map[$subId] = ['views' => 0, 'downloads' => 0];
                    }
                    $map[$subId]['downloads'] += (int) ($row->metric ?? 0);
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $map;
    }

    private function fetchSingleArticleTotalsByType(int $submissionId, int $contextId, $templateMgr = null): array
    {
        $views = 0;
        $downloads = 0;

        $extractTotalsFromMap = function ($byType): array {
            $arr = (array) $byType;
            return [
                'views' => (int) ($arr['abstractViews'] ?? $arr['abstract'] ?? 0),
                'downloads' => (int) ($arr['pdfViews'] ?? $arr['pdf'] ?? 0)
                    + (int) ($arr['htmlViews'] ?? $arr['html'] ?? 0)
                    + (int) ($arr['otherViews'] ?? $arr['other'] ?? 0),
            ];
        };

        if ($templateMgr && method_exists($templateMgr, 'getTemplateVars')) {
            $tplByType = $templateMgr->getTemplateVars('metricsByType');
            if ($tplByType) {
                $parsed = $extractTotalsFromMap($tplByType);
                $views = max($views, $parsed['views']);
                $downloads = max($downloads, $parsed['downloads']);
            }
        }

        $hasValidByType = false;
        try {
            $statsService = app()->get('publicationStats');
            if ($statsService && method_exists($statsService, 'getTotalsByType')) {
                $byType = $statsService->getTotalsByType($submissionId, $contextId, null, null);
                $byTypeArr = (array) $byType;
                if (array_key_exists('abstract', $byTypeArr) || array_key_exists('abstractViews', $byTypeArr)) {
                    $parsed = $extractTotalsFromMap($byTypeArr);
                    $views = max($views, $parsed['views']);
                    $downloads = max($downloads, $parsed['downloads']);
                    $hasValidByType = ($views > 0 || $downloads > 0);
                }
            }

            if (!$hasValidByType && $statsService && method_exists($statsService, 'getTotals')) {
                if ($views === 0) {
                    $subTotals = $statsService->getTotals([
                        'contextIds' => [$contextId],
                        'submissionIds' => [$submissionId],
                        'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION],
                    ]);
                    $views = is_numeric($subTotals) ? (int) $subTotals : 0;
                }
                if ($downloads === 0) {
                    $fileTotals = $statsService->getTotals([
                        'contextIds' => [$contextId],
                        'submissionIds' => [$submissionId],
                        'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION_FILE],
                    ]);
                    $downloads = is_numeric($fileTotals) ? (int) $fileTotals : 0;
                }
            }
        } catch (\Throwable $e) {
        }

        if (!$hasValidByType && ($views === 0 || $downloads === 0)) {
            try {
                if ($views === 0) {
                    $dbViews = (int) \Illuminate\Support\Facades\DB::table('metrics_submission')
                        ->where('context_id', $contextId)
                        ->where('submission_id', $submissionId)
                        ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
                        ->sum('metric');
                    if ($dbViews > 0) {
                        $views = $dbViews;
                    }
                }
                if ($downloads === 0) {
                    $dbDownloads = (int) \Illuminate\Support\Facades\DB::table('metrics_submission')
                        ->where('context_id', $contextId)
                        ->where('submission_id', $submissionId)
                        ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION_FILE)
                        ->sum('metric');
                    if ($dbDownloads > 0) {
                        $downloads = $dbDownloads;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        return ['views' => $views, 'downloads' => $downloads];
    }

    private function fetchContextTotalViews(int $contextId): int
    {
        try {
            if (Schema::hasTable('metrics_context')) {
                $dbTotal = (int) DB::table('metrics_context')
                    ->where('context_id', $contextId)
                    ->sum('metric');
                if ($dbTotal > 0) {
                    return $dbTotal;
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $contextStats = app()->get('contextStats');
            if ($contextStats && method_exists($contextStats, 'getTotal')) {
                return (int) $contextStats->getTotal(['contextIds' => [$contextId]]);
            }
        } catch (\Throwable $e) {
            return 0;
        }
        return 0;
    }

    private function fetchRealDailySeries30(int $contextId): array
    {
        $endDate = date('Y-m-d');
        $startDate = date('Y-m-d', strtotime('-30 days'));
        $dimDay = defined('PKP\statistics\PKPStatisticsHelper::STATISTICS_DIMENSION_DAY')
            ? PKPStatisticsHelper::STATISTICS_DIMENSION_DAY
            : 'day';

        $viewsByDate = [];
        $downloadsByDate = [];
        $contextByDate = [];

        try {
            $pubStats = app()->get('publicationStats');
            if ($pubStats && method_exists($pubStats, 'getTimeline')) {
                $viewTimeline = $this->safeStatsCall(
                    fn ($args) => $pubStats->getTimeline($dimDay, $args),
                    [
                        'contextIds' => [$contextId],
                        'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION],
                        'dateStart' => $startDate,
                        'dateEnd' => $endDate,
                    ]
                );
                foreach ($viewTimeline as $item) {
                    $dKey = substr((string) ($item['date'] ?? ''), 0, 10);
                    if ($dKey !== '') {
                        $viewsByDate[$dKey] = (int) ($item['value'] ?? 0);
                    }
                }

                $dlTimeline = $this->safeStatsCall(
                    fn ($args) => $pubStats->getTimeline($dimDay, $args),
                    [
                        'contextIds' => [$contextId],
                        'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION_FILE],
                        'dateStart' => $startDate,
                        'dateEnd' => $endDate,
                    ]
                );
                foreach ($dlTimeline as $item) {
                    $dKey = substr((string) ($item['date'] ?? ''), 0, 10);
                    if ($dKey !== '') {
                        $downloadsByDate[$dKey] = (int) ($item['value'] ?? 0);
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $ctxStats = app()->get('contextStats');
            if ($ctxStats && method_exists($ctxStats, 'getTimeline')) {
                $ctxTimeline = $this->safeStatsCall(
                    fn ($args) => $ctxStats->getTimeline($dimDay, $args),
                    [
                        'contextIds' => [$contextId],
                        'dateStart' => $startDate,
                        'dateEnd' => $endDate,
                    ]
                );
                foreach ($ctxTimeline as $item) {
                    $dKey = substr((string) ($item['date'] ?? ''), 0, 10);
                    if ($dKey !== '') {
                        $contextByDate[$dKey] = (int) ($item['value'] ?? 0);
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        $todayKey = date('Y-m-d');
        $todayTotal = ($viewsByDate[$todayKey] ?? 0) + ($downloadsByDate[$todayKey] ?? 0) + ($contextByDate[$todayKey] ?? 0);
        $startOffset = ($todayTotal > 0) ? 29 : 30;
        $endOffset = ($todayTotal > 0) ? 0 : 1;

        $series = [];
        for ($offset = $startOffset; $offset >= $endOffset; $offset--) {
            $ts = strtotime("-{$offset} days");
            $dateKey = date('Y-m-d', $ts);
            $views = $viewsByDate[$dateKey] ?? 0;
            $downloads = $downloadsByDate[$dateKey] ?? 0;
            $ctxViews = $contextByDate[$dateKey] ?? 0;
            $reads = $views + $downloads;
            $totalVisits = $reads + $ctxViews;

            $series[] = [
                'date' => $dateKey,
                'isToday' => ($offset === $endOffset),
                'shortLabel' => date('d M', $ts),
                'fullLabel' => date('D, d M Y', $ts),
                'visitors' => $totalVisits,
                'reads' => $reads,
                'views' => $views,
                'downloads' => $downloads,
                'homepageViews' => $ctxViews,
            ];
        }

        return $series;
    }

    private function fetchRealTopCountries(int $contextId): array
    {
        try {
            $rows = [];
            if (Schema::hasTable('metrics_submission_geo_monthly')) {
                $rows = DB::table('metrics_submission_geo_monthly')
                    ->select('country', DB::raw('SUM(metric) as total_metric'))
                    ->where('context_id', $contextId)
                    ->whereNotNull('country')
                    ->where('country', '!=', '')
                    ->groupBy('country')
                    ->orderByDesc('total_metric')
                    ->limit(10)
                    ->get();
            }

            if (empty($rows) || count($rows) === 0) {
                if (Schema::hasTable('metrics_submission_geo_daily')) {
                    $rows = DB::table('metrics_submission_geo_daily')
                        ->select('country', DB::raw('SUM(metric) as total_metric'))
                        ->where('context_id', $contextId)
                        ->whereNotNull('country')
                        ->where('country', '!=', '')
                        ->groupBy('country')
                        ->orderByDesc('total_metric')
                        ->limit(10)
                        ->get();
                }
            }

            if (empty($rows) || count($rows) === 0) {
                return [];
            }

            $totalAll = 0;
            if (Schema::hasTable('metrics_submission_geo_monthly')) {
                $totalAll = (int) DB::table('metrics_submission_geo_monthly')
                    ->where('context_id', $contextId)
                    ->whereNotNull('country')
                    ->where('country', '!=', '')
                    ->sum('metric');
            }
            if ($totalAll <= 0 && Schema::hasTable('metrics_submission_geo_daily')) {
                $totalAll = (int) DB::table('metrics_submission_geo_daily')
                    ->where('context_id', $contextId)
                    ->whereNotNull('country')
                    ->where('country', '!=', '')
                    ->sum('metric');
            }
            if ($totalAll <= 0) {
                return [];
            }

            $result = [];
            foreach ($rows as $row) {
                $isoCode = strtoupper(trim((string) ($row->country ?? '')));
                $count = (int) ($row->total_metric ?? 0);
                if ($isoCode === '' || $count <= 0) {
                    continue;
                }
                $result[] = [
                    'code' => strtolower($isoCode),
                    'name' => $this->resolveCountryName($isoCode),
                    'count' => $count,
                    'percent' => round(($count / $totalAll) * 100, 1),
                ];
            }

            return $result;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function safeStatsCall(callable $fn, array $args): iterable
    {
        try {
            $res = $fn($args);
            return is_iterable($res) ? $res : [];
        } catch (\TypeError $e) {
            if (isset($args['dateStart']) && is_string($args['dateStart'])) {
                $args['dateStart'] = new \DateTimeImmutable($args['dateStart']);
            }
            if (isset($args['dateEnd']) && is_string($args['dateEnd'])) {
                $args['dateEnd'] = new \DateTimeImmutable($args['dateEnd']);
            }
            try {
                $res = $fn($args);
                return is_iterable($res) ? $res : [];
            } catch (\Throwable $inner) {
                return [];
            }
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function getCachedAllTimeMetrics(int $contextId): array
    {
        $dayStamp = date('Ymd');
        return $this->getCachedData(
            "kisi_smk_alltime_totals_v3_{$contextId}_{$dayStamp}",
            fn () => $this->fetchSubmissionMetricsMap($contextId, null, null)
        );
    }

    private function buildSubmissionMetricsLookup(int $contextId): array
    {
        $totals = $this->getCachedAllTimeMetrics($contextId);
        if (empty($totals)) {
            return [];
        }
        $submissions = $this->getCachedPublishedSubmissions($contextId);
        $lookup = [];
        foreach ($totals as $subId => $m) {
            $entry = [
                'views' => (int) ($m['views'] ?? 0),
                'downloads' => (int) ($m['downloads'] ?? 0),
            ];
            $lookup[(string) $subId] = $entry;
            if (isset($submissions[$subId]['bestId'])) {
                $best = (string) $submissions[$subId]['bestId'];
                $lookup[$best] = $entry;
                $lookup[strtolower($best)] = $entry;
            }
        }
        return $lookup;
    }

    private function getSubmissionsStateSignature(int $contextId): string
    {
        if (isset($this->submissionsSigCache[$contextId])) {
            return $this->submissionsSigCache[$contextId];
        }

        $parts = [(string) $contextId];
        try {
            $q = DB::table('submissions as s')
                ->join('publications as p', 'p.publication_id', '=', 's.current_publication_id')
                ->where('s.context_id', $contextId)
                ->where('s.status', Submission::STATUS_PUBLISHED);

            $select = 'COUNT(*) as cnt, COALESCE(MAX(s.submission_id), 0) as max_sid, COALESCE(MAX(p.publication_id), 0) as max_pid';
            if (Schema::hasColumn('submissions', 'last_modified')) {
                $select .= ', MAX(s.last_modified) as sub_mod';
            }
            if (Schema::hasColumn('publications', 'last_modified')) {
                $select .= ', MAX(p.last_modified) as pub_mod';
            }
            $row = $q->selectRaw($select)->first();
            if ($row) {
                $parts[] = (string) ($row->cnt ?? 0);
                $parts[] = (string) ($row->max_sid ?? 0);
                $parts[] = (string) ($row->max_pid ?? 0);
                $parts[] = (string) ($row->sub_mod ?? '');
                $parts[] = (string) ($row->pub_mod ?? '');
            }
            if (Schema::hasTable('publication_categories') && Schema::hasTable('categories')) {
                $catCount = (int) DB::table('publication_categories as pc')
                    ->join('categories as c', 'c.category_id', '=', 'pc.category_id')
                    ->where('c.context_id', $contextId)
                    ->count();
                $parts[] = 'cat' . $catCount;
            }
            if (Schema::hasTable('publication_settings')) {
                $psCount = (int) DB::table('publication_settings as ps')
                    ->join('publications as p', 'p.publication_id', '=', 'ps.publication_id')
                    ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
                    ->where('s.context_id', $contextId)
                    ->where('s.status', Submission::STATUS_PUBLISHED)
                    ->whereColumn('s.current_publication_id', 'p.publication_id')
                    ->whereIn('ps.setting_name', ['subjects', 'keywords', 'abstract'])
                    ->count();
                $parts[] = 'ps' . $psCount;
            }
        } catch (\Throwable $e) {
            $parts[] = date('YmdH');
        }

        $sig = substr(md5(implode('|', $parts)), 0, 12);
        $this->submissionsSigCache[$contextId] = $sig;
        return $sig;
    }

    private function extractPublicationAuthorsString($publication): string
    {
        if (!$publication || !method_exists($publication, 'getData')) {
            return '';
        }
        $authors = $publication->getData('authors');
        if (empty($authors) && method_exists($publication, 'getId')) {
            $pubId = (int) $publication->getId();
            if ($pubId > 0) {
                try {
                    $authors = Repo::author()->getCollector()->filterByPublicationIds([$pubId])->getMany();
                } catch (\Throwable $e) {
                    $authors = [];
                }
            }
        }
        $names = [];
        if (is_iterable($authors)) {
            foreach ($authors as $author) {
                if (!is_object($author)) {
                    continue;
                }
                $given = method_exists($author, 'getLocalizedGivenName') ? trim((string) $author->getLocalizedGivenName()) : '';
                $family = method_exists($author, 'getLocalizedFamilyName') ? trim((string) $author->getLocalizedFamilyName()) : '';
                $full = trim($given . ' ' . $family);
                if ($full === '' && method_exists($author, 'getFullName')) {
                    $full = trim((string) $author->getFullName(false));
                }
                if ($full !== '') {
                    $names[] = $full;
                }
            }
        }
        return implode(', ', $names);
    }

    private function extractPublicationCoverMeta($publication): array
    {
        $uploadName = '';
        $altText = '';
        if (!$publication) {
            return ['uploadName' => '', 'altText' => ''];
        }
        if (method_exists($publication, 'getLocalizedData')) {
            $loc = $publication->getLocalizedData('coverImage');
            if (is_array($loc) && !empty($loc['uploadName'])) {
                $uploadName = trim((string) $loc['uploadName']);
                $altText = trim((string) ($loc['altText'] ?? ''));
            }
        }
        if ($uploadName === '' && method_exists($publication, 'getData')) {
            $all = $publication->getData('coverImage');
            if (is_array($all)) {
                if (!empty($all['uploadName'])) {
                    $uploadName = trim((string) $all['uploadName']);
                    $altText = trim((string) ($all['altText'] ?? ''));
                } else {
                    foreach ($all as $item) {
                        if (is_array($item) && !empty($item['uploadName'])) {
                            $uploadName = trim((string) $item['uploadName']);
                            $altText = trim((string) ($item['altText'] ?? ''));
                            break;
                        }
                    }
                }
            }
        }
        return ['uploadName' => $uploadName, 'altText' => $altText];
    }

    private function getCachedPublishedSubmissions(int $contextId): array
    {
        $stateSig = $this->getSubmissionsStateSignature($contextId);
        return $this->getCachedData(
            "kisi_smk_pub_submissions_v4_{$contextId}_{$stateSig}",
            function () use ($contextId): array {
                $indexed = [];
                $rawEntries = [];
                $pubIds = [];
                try {
                    $submissions = Repo::submission()
                        ->getCollector()
                        ->filterByContextIds([$contextId])
                        ->filterByStatus([Submission::STATUS_PUBLISHED])
                        ->getMany();

                    foreach ($submissions as $submission) {
                        $publication = $submission->getCurrentPublication();
                        if (!$publication) {
                            continue;
                        }
                        $subId = (int) $submission->getId();
                        $pubId = method_exists($publication, 'getId') ? (int) $publication->getId() : 0;
                        if ($pubId > 0) {
                            $pubIds[] = $pubId;
                        }
                        $coverMeta = $this->extractPublicationCoverMeta($publication);
                        $rawEntries[$subId] = [
                            'id' => $subId,
                            'pubId' => $pubId,
                            'bestId' => (string) $submission->getBestId(),
                            'title' => trim(strip_tags((string) $publication->getLocalizedFullTitle())) ?: ('Article #' . $subId),
                            'authors' => $this->extractPublicationAuthorsString($publication),
                            'pages' => trim((string) ($publication->getData('pages') ?? '')),
                            'coverUploadName' => $coverMeta['uploadName'],
                            'coverAlt' => $coverMeta['altText'],
                            'datePublished' => substr((string) ($publication->getData('datePublished') ?? ''), 0, 10),
                            'issueId' => (int) ($publication->getData('issueId') ?? 0),
                            'publication' => $publication,
                        ];
                    }

                    $textsByPub = $this->fetchPublicationTextsByPubIds($pubIds);
                    foreach ($rawEntries as $subId => $item) {
                        $structuredTexts = $textsByPub[$item['pubId']]['structured'] ?? [];
                        $proseTexts = $textsByPub[$item['pubId']]['prose'] ?? [];
                        if (method_exists($item['publication'], 'getLocalizedData')) {
                            foreach (['subjects', 'keywords'] as $field) {
                                $this->flattenMixedTexts($item['publication']->getLocalizedData($field), $structuredTexts);
                            }
                            $this->flattenMixedTexts($item['publication']->getLocalizedData('abstract'), $proseTexts);
                        }
                        $indexed[$subId] = [
                            'id' => $item['id'],
                            'bestId' => $item['bestId'],
                            'title' => $item['title'],
                            'authors' => $item['authors'],
                            'pages' => $item['pages'],
                            'coverUploadName' => $item['coverUploadName'],
                            'coverAlt' => $item['coverAlt'],
                            'datePublished' => $item['datePublished'],
                            'issueId' => $item['issueId'],
                            'sdgs' => $this->extractSdgsFromTexts($structuredTexts, $proseTexts),
                        ];
                    }
                } catch (\Throwable $e) {
                    return [];
                }

                return $indexed;
            }
        );
    }

    private function getPublishedIssuesData($request, string $contextPath, int $contextId): array
    {
        $dispatcher = Application::get()->getDispatcher();
        $result = [];
        try {
            $issues = Repo::issue()
                ->getCollector()
                ->filterByContextIds([$contextId])
                ->filterByPublished(true)
                ->getMany();

            foreach ($issues as $issue) {
                $issId = (int) $issue->getId();
                $result[$issId] = [
                    'id' => $issId,
                    'title' => (string) $issue->getIssueIdentification(),
                    'url' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $contextPath, 'issue', 'view', [$issue->getBestIssueId()]),
                ];
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $result;
    }

    private function getPublishedIssueTitles(int $contextId): array
    {
        $titles = [];
        try {
            $issues = Repo::issue()
                ->getCollector()
                ->filterByContextIds([$contextId])
                ->filterByPublished(true)
                ->getMany();

            foreach ($issues as $issue) {
                $titles[(int) $issue->getId()] = (string) $issue->getIssueIdentification();
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $titles;
    }

    private function countUniquePublishedAuthors(int $contextId): int
    {
        try {
            $rows = DB::table('authors as a')
                ->join('publications as p', 'p.publication_id', '=', 'a.publication_id')
                ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
                ->leftJoin('author_settings as ag', static function ($join): void {
                    $join->on('ag.author_id', '=', 'a.author_id')
                        ->where('ag.setting_name', '=', 'givenName');
                })
                ->leftJoin('author_settings as af', static function ($join): void {
                    $join->on('af.author_id', '=', 'a.author_id')
                        ->where('af.setting_name', '=', 'familyName');
                })
                ->where('s.context_id', $contextId)
                ->where('s.status', Submission::STATUS_PUBLISHED)
                ->whereColumn('s.current_publication_id', 'p.publication_id')
                ->select('ag.setting_value as given_name', 'af.setting_value as family_name')
                ->distinct()
                ->get();

            $uniqueNames = [];
            foreach ($rows as $row) {
                $full = strtolower(trim(preg_replace('/\s+/', ' ', ($row->given_name ?? '') . ' ' . ($row->family_name ?? ''))));
                if ($full !== '') {
                    $uniqueNames[$full] = true;
                }
            }
            return count($uniqueNames);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function fetchSdgCategorySubmissionIds(int $contextId): array
    {
        try {
            if (!Schema::hasTable('categories') || !Schema::hasTable('publication_categories')) {
                return [];
            }

            $sdgCategoryIds = DB::table('categories')
                ->where('context_id', $contextId)
                ->where('path', 'sdgs')
                ->pluck('category_id')
                ->map(static fn ($v): int => (int) $v)
                ->all();

            if (!empty($sdgCategoryIds) && Schema::hasColumn('categories', 'parent_id')) {
                $childIds = DB::table('categories')
                    ->where('context_id', $contextId)
                    ->whereIn('parent_id', $sdgCategoryIds)
                    ->pluck('category_id')
                    ->map(static fn ($v): int => (int) $v)
                    ->all();
                $sdgCategoryIds = array_values(array_unique(array_merge($sdgCategoryIds, $childIds)));
            }

            if (empty($sdgCategoryIds)) {
                return [];
            }

            return DB::table('publication_categories as pc')
                ->join('publications as p', 'p.publication_id', '=', 'pc.publication_id')
                ->join('submissions as s', 's.submission_id', '=', 'p.submission_id')
                ->whereIn('pc.category_id', $sdgCategoryIds)
                ->where('s.context_id', $contextId)
                ->where('s.status', Submission::STATUS_PUBLISHED)
                ->whereColumn('s.current_publication_id', 'p.publication_id')
                ->distinct()
                ->pluck('s.submission_id')
                ->map(static fn ($v): int => (int) $v)
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function countSdgPublishedArticles(int $contextId, array $submissions): int
    {
        $union = [];
        foreach ($this->fetchSdgCategorySubmissionIds($contextId) as $subId) {
            if ($subId > 0) {
                $union[$subId] = true;
            }
        }
        foreach ($submissions as $subId => $meta) {
            if (!empty($meta['sdgs'])) {
                $union[(int) $subId] = true;
            }
        }
        return count($union);
    }

    private function extractPublicationSdgs($publication): array
    {
        if (!$publication) {
            return [];
        }

        $structuredTexts = [];
        $proseTexts = [];
        $pubId = method_exists($publication, 'getId') ? (int) $publication->getId() : 0;
        if ($pubId > 0) {
            $textsMap = $this->fetchPublicationTextsByPubIds([$pubId]);
            $structuredTexts = $textsMap[$pubId]['structured'] ?? [];
            $proseTexts = $textsMap[$pubId]['prose'] ?? [];
        }

        if (method_exists($publication, 'getLocalizedData')) {
            foreach (['subjects', 'keywords'] as $field) {
                $this->flattenMixedTexts($publication->getLocalizedData($field), $structuredTexts);
            }
            $this->flattenMixedTexts($publication->getLocalizedData('abstract'), $proseTexts);
        }

        return $this->extractSdgsFromTexts($structuredTexts, $proseTexts);
    }

    private function fetchPublicationTextsByPubIds(array $publicationIds): array
    {
        $pubIds = array_values(array_unique(array_filter(array_map('intval', $publicationIds), static fn (int $id): bool => $id > 0)));
        if (empty($pubIds)) {
            return [];
        }

        $map = [];
        foreach ($pubIds as $pid) {
            $map[$pid] = ['structured' => [], 'prose' => []];
        }

        try {
            if (Schema::hasTable('controlled_vocabs') && Schema::hasTable('controlled_vocab_entries') && Schema::hasTable('controlled_vocab_entry_settings')) {
                $rows = DB::table('controlled_vocabs as cv')
                    ->join('controlled_vocab_entries as cve', 'cve.controlled_vocab_id', '=', 'cv.controlled_vocab_id')
                    ->join('controlled_vocab_entry_settings as cves', 'cves.controlled_vocab_entry_id', '=', 'cve.controlled_vocab_entry_id')
                    ->whereIn('cv.assoc_id', $pubIds)
                    ->whereIn('cv.symbolic', ['submissionKeyword', 'submissionSubject', 'submissionDiscipline'])
                    ->whereNotNull('cves.setting_value')
                    ->where('cves.setting_value', '!=', '')
                    ->select('cv.assoc_id as publication_id', 'cves.setting_value')
                    ->get();

                foreach ($rows as $row) {
                    $pid = (int) $row->publication_id;
                    $val = trim((string) $row->setting_value);
                    if ($val !== '') {
                        $map[$pid]['structured'][] = $val;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            if (Schema::hasTable('publication_settings')) {
                $psRows = DB::table('publication_settings')
                    ->whereIn('publication_id', $pubIds)
                    ->whereIn('setting_name', ['subjects', 'keywords', 'abstract'])
                    ->whereNotNull('setting_value')
                    ->where('setting_value', '!=', '')
                    ->select('publication_id', 'setting_name', 'setting_value')
                    ->get();

                foreach ($psRows as $row) {
                    $pid = (int) $row->publication_id;
                    $raw = trim((string) $row->setting_value);
                    if ($raw === '') {
                        continue;
                    }
                    $bucket = ((string) $row->setting_name === 'abstract') ? 'prose' : 'structured';
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $this->flattenMixedTexts($decoded, $map[$pid][$bucket]);
                    } else {
                        $map[$pid][$bucket][] = $raw;
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        return $map;
    }

    private function flattenMixedTexts($value, ?array &$out): void
    {
        if ($out === null) {
            $out = [];
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->flattenMixedTexts($item, $out);
            }
            return;
        }
        if (is_object($value)) {
            if (method_exists($value, 'getLocalizedData')) {
                $this->flattenMixedTexts($value->getLocalizedData('name'), $out);
            } elseif (method_exists($value, 'toArray')) {
                $this->flattenMixedTexts($value->toArray(), $out);
            } elseif (method_exists($value, '__toString')) {
                $this->flattenMixedTexts((string) $value, $out);
            }
        }
    }

    private function extractSdgsFromTexts(array $structuredTexts, array $proseTexts = []): array
    {
        $detected = [];
        $appendNum = static function ($numStr) use (&$detected): void {
            $num = (int) $numStr;
            if ($num >= 1 && $num <= 17 && !in_array($num, $detected, true)) {
                $detected[] = $num;
            }
        };

        $structuredClean = [];
        foreach ($structuredTexts as $t) {
            $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $t), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($plain !== '') {
                $structuredClean[] = $plain;
            }
        }
        $combinedStructured = trim(implode(' ; ', array_unique($structuredClean)));

        if ($combinedStructured !== '') {
            if (preg_match_all('/(?:sdgs?|goals?|tujuan)(?:\s*(?:goals?|tujuan|no\.?|nomor|#|:|-|\(?sdgs?\)?))*\s*(1[0-7]|0?[1-9])\b/iu', $combinedStructured, $matches)) {
                foreach ($matches[1] as $numStr) {
                    $appendNum($numStr);
                }
            }
        }

        $proseClean = [];
        foreach ($proseTexts as $p) {
            $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $p), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($plain !== '') {
                $proseClean[] = $plain;
            }
        }
        $combinedProse = trim(implode(' ; ', array_unique($proseClean)));

        if ($combinedProse !== '') {
            if (preg_match_all('/\b(?:sustainable\s+development\s+goals?(?:\s*\(\s*(?:tpb|sdgs?)\s*\))?|tujuan\s+pembangunan\s+berkelanjutan(?:\s*\(\s*(?:tpb|sdgs?)\s*\))?|sdgs?)(?:\s*(?:goals?|tujuan|no\.?|nomor|#|:|-|\)|,))*\s*(1[0-7]|0?[1-9])\b/iu', $combinedProse, $pMatches)) {
                foreach ($pMatches[1] as $numStr) {
                    $appendNum($numStr);
                }
            }
            if (preg_match('/\b(?:sustainable\s+development\s+goals?|tujuan\s+pembangunan\s+berkelanjutan|sdgs?)\b/iu', $combinedProse, $anchorMatch, PREG_OFFSET_CAPTURE)) {
                $tail = substr($combinedProse, (int) $anchorMatch[0][1]);
                if (preg_match_all('/\b(?:goals?|tujuan)\s*(?:#|:|-)?\s*(1[0-7]|0?[1-9])\b(?=\s*(?:\(|:|,|;|\.|—|–|-|\band\b|\bdan\b))/iu', $tail, $gMatches)) {
                    foreach ($gMatches[1] as $numStr) {
                        $appendNum($numStr);
                    }
                }
            }
        }

        $sdgNames = [
            1 => 'no poverty',
            2 => 'zero hunger',
            3 => 'good health and well-being',
            4 => 'quality education',
            5 => 'gender equality',
            6 => 'clean water and sanitation',
            7 => 'affordable and clean energy',
            8 => 'decent work and economic growth',
            9 => 'industry, innovation and infrastructure',
            10 => 'reduced inequalities',
            11 => 'sustainable cities and communities',
            12 => 'responsible consumption and production',
            13 => 'climate action',
            14 => 'life below water',
            15 => 'life on land',
            16 => 'peace, justice and strong institutions',
            17 => 'partnerships for the goals',
        ];

        if (empty($detected) && $combinedStructured !== '') {
            $lowerStruct = strtolower($combinedStructured);
            foreach ($sdgNames as $num => $label) {
                if (str_contains($lowerStruct, $label)) {
                    $appendNum($num);
                }
            }
        }

        if ($combinedProse !== '' && preg_match('/\b(?:sustainable\s+development\s+goals?|tujuan\s+pembangunan\s+berkelanjutan|sdgs?)\b/iu', $combinedProse, $anchorMatch2, PREG_OFFSET_CAPTURE)) {
            $lowerTail = strtolower(substr($combinedProse, (int) $anchorMatch2[0][1]));
            foreach ($sdgNames as $num => $label) {
                if (str_contains($lowerTail, $label)) {
                    $appendNum($num);
                }
            }
        }

        return $detected;
    }

    private function sumMetricsMap(array $metricsMap): int
    {
        $total = 0;
        foreach ($metricsMap as $item) {
            $total += ($item['views'] ?? 0) + ($item['downloads'] ?? 0);
        }
        return $total;
    }

    private function resolveCountryName(string $isoCode): string
    {
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-' . $isoCode, 'en');
            if ($name && strtoupper($name) !== $isoCode) {
                return $name;
            }
        }

        $common = [
            'ID' => 'Indonesia',
            'MY' => 'Malaysia',
            'US' => 'United States',
            'SG' => 'Singapore',
            'AU' => 'Australia',
            'JP' => 'Japan',
            'TL' => 'Timor-Leste',
            'GB' => 'United Kingdom',
            'IN' => 'India',
            'NL' => 'Netherlands',
            'DE' => 'Germany',
            'CN' => 'China',
            'KR' => 'South Korea',
            'PH' => 'Philippines',
            'TH' => 'Thailand',
            'VN' => 'Vietnam',
            'CA' => 'Canada',
            'FR' => 'France',
            'BR' => 'Brazil',
        ];

        return $common[$isoCode] ?? $isoCode;
    }

    private function extractPublicationRawCitations($publication, $templateMgr = null): array
    {
        $items = [];

        $sources = [];
        if ($templateMgr && method_exists($templateMgr, 'getTemplateVars')) {
            $tplCits = $templateMgr->getTemplateVars('parsedCitations');
            if ($tplCits) {
                $sources[] = $tplCits;
            }
        }
        if ($publication && method_exists($publication, 'getData')) {
            $pubCits = $publication->getData('citations');
            if ($pubCits) {
                $sources[] = $pubCits;
            }
        }

        foreach ($sources as $src) {
            if (!is_iterable($src)) {
                continue;
            }
            foreach ($src as $citObj) {
                $raw = '';
                if (is_object($citObj) && method_exists($citObj, 'getRawCitation')) {
                    $raw = trim((string) $citObj->getRawCitation());
                } elseif (is_string($citObj)) {
                    $raw = trim($citObj);
                }
                if ($raw !== '') {
                    $items[] = $raw;
                }
            }
            if (!empty($items)) {
                return array_slice($items, 0, 80);
            }
        }

        $pubId = ($publication && method_exists($publication, 'getId')) ? (int) $publication->getId() : 0;
        if ($pubId > 0) {
            try {
                if (Schema::hasTable('citations')) {
                    $rows = DB::table('citations')
                        ->where('publication_id', $pubId)
                        ->orderBy('seq')
                        ->limit(80)
                        ->pluck('raw_citation');
                    foreach ($rows as $r) {
                        $trimmed = trim((string) $r);
                        if ($trimmed !== '') {
                            $items[] = $trimmed;
                        }
                    }
                    if (!empty($items)) {
                        return $items;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        if ($publication && method_exists($publication, 'getData')) {
            $rawBlock = (string) ($publication->getData('citationsRaw') ?? '');
            if ($rawBlock !== '') {
                foreach (preg_split('/\r\n|\r|\n/', $rawBlock) ?: [] as $line) {
                    $trimmed = trim($line);
                    if ($trimmed !== '') {
                        $items[] = $trimmed;
                    }
                }
            }
        }

        return array_slice($items, 0, 80);
    }

    private function resolveCitationsBatch(array $rawCitations): array
    {
        $parsedList = [];
        foreach ($rawCitations as $idx => $raw) {
            $parsedList[$idx] = $this->parseSingleCitation($raw, $idx);
        }

        $explicitDoisByIdx = [];
        $crossrefBibRequests = [];
        foreach ($parsedList as $idx => $info) {
            if ($info['doi'] !== '') {
                $explicitDoisByIdx[$idx] = strtolower($info['doi']);
            } elseif ($info['titleWordCount'] >= 4 && mb_strlen($info['title'], 'UTF-8') >= 22) {
                $queryStr = mb_substr($info['cleanBody'], 0, 300, 'UTF-8');
                $crossrefBibRequests['bib_' . $idx] = 'https://api.crossref.org/works?rows=2&query.bibliographic=' . rawurlencode($queryStr);
            }
        }

        if (!empty($explicitDoisByIdx)) {
            $crMetaByDoi = $this->batchVerifyCrossrefDois(array_values(array_unique($explicitDoisByIdx)));
            foreach ($explicitDoisByIdx as $idx => $lowerDoi) {
                if (isset($crMetaByDoi[$lowerDoi])) {
                    $meta = $crMetaByDoi[$lowerDoi];
                    $parsedList[$idx]['verifiedCrossrefDoi'] = $meta['doi'];
                    if ($meta['title'] !== '' && mb_strlen($meta['title'], 'UTF-8') >= 10) {
                        $parsedList[$idx]['title'] = $meta['title'];
                        $parsedList[$idx]['titleWordCount'] = count($this->normalizeTitleTokens($meta['title']));
                    }
                    if ($parsedList[$idx]['firstAuthor'] === '' && $meta['firstAuthor'] !== '') {
                        $parsedList[$idx]['firstAuthor'] = $meta['firstAuthor'];
                    }
                    if ($parsedList[$idx]['year'] === '' && $meta['year'] !== '') {
                        $parsedList[$idx]['year'] = $meta['year'];
                    }
                }
            }
        }

        if (!empty($crossrefBibRequests)) {
            $crResponses = $this->runConcurrentGetRequests($crossrefBibRequests, 5.5);
            foreach ($parsedList as $idx => &$info) {
                if (!isset($crResponses['bib_' . $idx])) {
                    continue;
                }
                $res = $crResponses['bib_' . $idx];
                if ($res['status'] !== 200) {
                    continue;
                }
                $json = json_decode($res['body'], true);
                $candidates = $json['message']['items'] ?? [];
                if (!is_array($candidates)) {
                    continue;
                }
                foreach ($candidates as $cand) {
                    $candDoi = trim((string) ($cand['DOI'] ?? ''));
                    $candTitle = trim(strip_tags((string) ($cand['title'][0] ?? '')));
                    if ($candDoi === '' || $candTitle === '') {
                        continue;
                    }
                    $candYear = (string) ($cand['issued']['date-parts'][0][0] ?? $cand['published']['date-parts'][0][0] ?? '');
                    if ($info['year'] !== '' && preg_match('/^\d{4}$/', $candYear)) {
                        if (abs((int) $info['year'] - (int) $candYear) > 1) {
                            continue;
                        }
                    }
                    $candFamily = trim((string) ($cand['author'][0]['family'] ?? ''));
                    if (!$info['isInstitutional'] && $info['firstAuthor'] !== '' && $candFamily !== '') {
                        if (!$this->authorSurnameMatches($info['firstAuthor'], $candFamily, $info['normFull'])) {
                            continue;
                        }
                    }
                    if ($this->isStrictTitleMatch($info['title'], $candTitle, $info['normFull'])) {
                        $info['doi'] = $candDoi;
                        $info['verifiedCrossrefDoi'] = $candDoi;
                        $info['title'] = $candTitle;
                        $info['titleWordCount'] = count($this->normalizeTitleTokens($candTitle));
                        if ($info['firstAuthor'] === '' && $candFamily !== '') {
                            $info['firstAuthor'] = $candFamily;
                        }
                        if ($info['year'] === '' && preg_match('/^\d{4}$/', $candYear)) {
                            $info['year'] = $candYear;
                        }
                        break;
                    }
                }
            }
            unset($info);
        }

        $doisForPubmed = [];
        foreach ($parsedList as $idx => $info) {
            if ($info['pmid'] === '' && $info['doi'] !== '') {
                $doisForPubmed[$idx] = strtolower($info['doi']);
            }
        }

        if (!empty($doisForPubmed)) {
            $doiMap = $this->batchLookupPubmedByDois(array_values(array_unique($doisForPubmed)));
            foreach ($doisForPubmed as $idx => $lowerDoi) {
                if (isset($doiMap[$lowerDoi])) {
                    $parsedList[$idx]['pmid'] = $doiMap[$lowerDoi]['pmid'];
                    if ($parsedList[$idx]['verifiedCrossrefDoi'] === '' && $doiMap[$lowerDoi]['title'] !== '') {
                        $parsedList[$idx]['title'] = $doiMap[$lowerDoi]['title'];
                        $parsedList[$idx]['titleWordCount'] = count($this->normalizeTitleTokens($doiMap[$lowerDoi]['title']));
                    }
                }
            }
        }

        $titlePubmedCandidates = [];
        foreach ($parsedList as $idx => $info) {
            if (
                $info['pmid'] === ''
                && $info['doi'] === ''
                && !$info['isInstitutional']
                && !$info['looksIndonesian']
                && $info['titleWordCount'] >= 6
                && count($titlePubmedCandidates) < 5
            ) {
                $titlePubmedCandidates[$idx] = $info['title'];
            }
        }
        if (!empty($titlePubmedCandidates)) {
            $this->lookupPubmedByExactTitles($parsedList, $titlePubmedCandidates);
        }

        $garudaRequests = [];
        foreach ($parsedList as $idx => $info) {
            if ($info['garudaId'] !== '') {
                continue;
            }
            if ($info['titleWordCount'] < 4 || mb_strlen($info['title'], 'UTF-8') < 22) {
                continue;
            }
            if ($info['doi'] !== '' && $this->isMajorInternationalPublisherDoi($info['doi'])) {
                continue;
            }
            if ($info['pmid'] !== '' && !$info['looksIndonesian'] && !$this->isIndonesianDoiPrefix($info['doi'])) {
                continue;
            }
            $garudaRequests[$idx] = 'https://garuda.kemdiktisaintek.go.id/documents?select=title&q=' . rawurlencode($info['title']);
        }

        if (!empty($garudaRequests)) {
            $garudaResponses = $this->runConcurrentGetRequests($garudaRequests, 4.2);
            foreach ($garudaResponses as $idx => $res) {
                if ($res['status'] !== 200 || $res['body'] === '') {
                    continue;
                }
                $matchedId = $this->matchGarudaDocumentId($res['body'], $parsedList[$idx]);
                if ($matchedId !== '') {
                    $parsedList[$idx]['garudaId'] = $matchedId;
                }
            }
        }

        $output = [];
        foreach ($parsedList as $idx => $info) {
            $links = [];
            if ($info['pmid'] !== '') {
                $links['pubmed'] = 'https://pubmed.ncbi.nlm.nih.gov/' . rawurlencode($info['pmid']) . '/';
            }
            if ($info['verifiedCrossrefDoi'] !== '') {
                $links['crossref'] = 'https://doi.org/' . str_replace(' ', '', $info['verifiedCrossrefDoi']);
            }
            if ($info['garudaId'] !== '') {
                $links['garuda'] = 'https://garuda.kemdiktisaintek.go.id/documents/detail/' . rawurlencode($info['garudaId']);
            }

            $canBuildScholar = ($info['verifiedCrossrefDoi'] !== '')
                || ($info['pmid'] !== '')
                || ($info['garudaId'] !== '')
                || ($info['titleWordCount'] >= 4 && $info['year'] !== '' && ($info['firstAuthor'] !== '' || $info['isInstitutional']));

            if ($canBuildScholar && $info['title'] !== '') {
                $queryParts = [trim(preg_replace('/\s+/u', ' ', str_replace('"', '', $info['title'])) ?? '')];
                if ($info['firstAuthor'] !== '') {
                    $queryParts[] = $info['firstAuthor'];
                }
                if ($info['year'] !== '') {
                    $queryParts[] = $info['year'];
                }
                $scholarQuery = trim(implode(' ', array_filter($queryParts)));
                if ($scholarQuery !== '') {
                    $links['scholar'] = 'https://scholar.google.com/scholar?q=' . rawurlencode($scholarQuery);
                }
            }

            $output[] = [
                'index' => $idx,
                'number' => $info['number'],
                'sig' => $info['sig'],
                'links' => $links,
            ];
        }

        return $output;
    }

    private function parseSingleCitation(string $raw, int $idx): array
    {
        $decoded = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = trim(preg_replace('/\s+/u', ' ', $decoded) ?? '');

        $number = (string) ($idx + 1);
        $cleanBody = $decoded;
        if (preg_match('/^(?:\[\s*(\d{1,3})\s*\]|\(\s*(\d{1,3})\s*\)|(\d{1,3})\s*[.)])\s*(.+)$/u', $decoded, $nm)) {
            $number = $nm[1] !== '' ? $nm[1] : ($nm[2] !== '' ? $nm[2] : $nm[3]);
            $cleanBody = trim($nm[4]);
        }

        $sig = substr(preg_replace('/[^a-z0-9]+/', '', strtolower($cleanBody)) ?? '', 0, 40);

        $doi = '';
        if (preg_match('/(?:doi\s*[:\s]\s*|https?:\/\/(?:dx\.)?doi\.org\/|https?:\/\/doi:\s*)?(10\.\d{4,9}\/[^\s"\'<>;]+)/i', $cleanBody, $dm)) {
            $candDoi = rtrim($dm[1], ".,;: \t\r\n]}>");
            while (str_ends_with($candDoi, ')') && substr_count($candDoi, ')') > substr_count($candDoi, '(')) {
                $candDoi = substr($candDoi, 0, -1);
            }
            $doi = $candDoi;
        }

        $pmid = '';
        if (preg_match('/(?:pmid\s*[:\s]\s*|pubmed\.ncbi\.nlm\.nih\.gov\/|ncbi\.nlm\.nih\.gov\/pubmed\/)(\d{5,9})\b/i', $cleanBody, $pm)) {
            $pmid = $pm[1];
        }

        $garudaId = '';
        if (preg_match('/garuda\.(?:kemdiktisaintek|kemdikbud|ristekbrin)\.go\.id\/documents\/detail\/(\d+)/i', $cleanBody, $gm)) {
            $garudaId = $gm[1];
        }

        $stripped = preg_replace('/\b(?:doi\s*[:\s]\s*10\.\S+|https?:\/\/\S+|pubmed\s+pmid\s*:\s*\d+|pmid\s*:\s*\d+|pubmed\s+central\s+pmcid\s*:\s*pmc\d+|pmcid\s*:\s*pmc\d+|available\s+from\s*:.*|tersedia\s+pada\s*:.*)/iu', ' ', $cleanBody) ?? $cleanBody;
        $stripped = preg_replace('/\[\s*(?:internet|serial\s+online|cited[^\]]*|diakses[^\]]*)\s*\]/iu', ' ', $stripped) ?? $stripped;
        $stripped = trim(preg_replace('/\s+/u', ' ', $stripped) ?? '');

        $year = '';
        if (preg_match('/\(\s*(19[5-9]\d|20[0-3]\d)[a-z]?\s*\)/u', $stripped, $ym)) {
            $year = $ym[1];
        } elseif (preg_match_all('/\b(19[5-9]\d|20[0-3]\d)\b/u', $stripped, $ymAll) && !empty($ymAll[1])) {
            $year = (string) end($ymAll[1]);
        }

        $normForSplit = preg_replace('/\b([A-Z])\.\s+(?=[A-Z]\.)/u', '$1.', $stripped) ?? $stripped;
        $normForSplit = preg_replace('/\bet\s+al\.\s+/iu', 'et al||SPLIT||', $normForSplit) ?? $normForSplit;

        $authorsRaw = '';
        $title = '';
        if (preg_match('/^([^.?]{3,140}?)\(\s*(?:19[5-9]\d|20[0-3]\d)[a-z]?\s*\)\.?\s*(.+)$/u', $normForSplit, $apaMatch)) {
            $authorsRaw = trim(str_replace('||SPLIT||', ' ', $apaMatch[1]), " .,;:");
            $rest = trim(str_replace('||SPLIT||', '. ', $apaMatch[2]));
            $parts = preg_split('/(?<=[.?])\s+/u', $rest, 2) ?: [];
            $title = trim((string) ($parts[0] ?? $rest), " .");
        } else {
            $vancNorm = str_replace('||SPLIT||', '. ', $normForSplit);
            $segments = preg_split('/(?<!\b[A-Z])\.\s+|\?\s+|(?<=\b[A-Z]{2})\.\s+|(?<=,\s[A-Z])\.\s+|(?<=\s[A-Z])\.\s+(?=[A-Z][a-z]{2,})/u', $vancNorm) ?: [];
            if (count($segments) < 2) {
                $segments = preg_split('/\.\s+|\?\s+/u', $vancNorm) ?: [];
            }
            if (count($segments) >= 2) {
                $authorsRaw = trim($segments[0], " .,;:");
                $title = trim($segments[1], " .");
                if (mb_strlen($title, 'UTF-8') < 14 && isset($segments[2])) {
                    $title = trim($title . '. ' . $segments[2], " .");
                }
            } else {
                $title = trim($vancNorm, " .");
            }
        }

        $isInstitutional = (bool) preg_match('/\b(kementerian|kemenkes|depkes|world\s+health|who|unicef|badan|dinas|pusat|bps|lembaga|perkumpulan|ikatan|united\s+nations|ministry|organization|tim\s+riskesdas)\b/iu', $authorsRaw);

        $firstAuthor = '';
        if (!$isInstitutional && $authorsRaw !== '') {
            $firstChunk = trim((string) (preg_split('/[,;&]|(\bet\s+al\b)/iu', $authorsRaw)[0] ?? ''));
            $firstChunk = preg_replace('/\s+[A-Z]{1,4}\.?$/u', '', $firstChunk) ?? $firstChunk;
            $tokens = preg_split('/\s+/u', trim($firstChunk)) ?: [];
            $candidateSurname = (string) end($tokens);
            if (count($tokens) >= 2 && in_array(strtolower($tokens[count($tokens) - 2]), ['de', 'van', 'von', 'bin', 'binti', 'al', 'el', 'la'], true)) {
                $candidateSurname = $tokens[count($tokens) - 2] . ' ' . $candidateSurname;
            }
            if (mb_strlen(preg_replace('/[^\p{L}]/u', '', $candidateSurname) ?? '', 'UTF-8') >= 2) {
                $firstAuthor = $candidateSurname;
            }
        }

        $looksIndonesian = (bool) preg_match('/\b(dan|pada|dengan|terhadap|hubungan|pengaruh|faktor|ibu\s+hamil|kesehatan|rumah\s+sakit|puskesmas|jurnal|kabupaten|kota|provinsi|universitas|poltekkes|stikes|di\s+wilayah|tahun)\b/iu', $cleanBody);
        $titleTokens = $this->normalizeTitleTokens($title);

        return [
            'number' => $number,
            'cleanBody' => $cleanBody,
            'normFull' => implode(' ', $this->normalizeTitleTokens($cleanBody)),
            'sig' => $sig,
            'doi' => $doi,
            'verifiedCrossrefDoi' => '',
            'pmid' => $pmid,
            'garudaId' => $garudaId,
            'year' => $year,
            'firstAuthor' => $firstAuthor,
            'isInstitutional' => $isInstitutional,
            'looksIndonesian' => $looksIndonesian,
            'title' => $title,
            'titleWordCount' => count($titleTokens),
        ];
    }

    private function batchVerifyCrossrefDois(array $lowerDois): array
    {
        $verified = [];
        if (empty($lowerDois)) {
            return $verified;
        }

        foreach (array_chunk($lowerDois, 25) as $chunk) {
            $filters = array_map(static fn (string $d): string => 'doi:' . $d, $chunk);
            $url = 'https://api.crossref.org/works?rows=50&select=DOI,title,author,issued&filter=' . rawurlencode(implode(',', $filters));
            $resp = $this->runConcurrentGetRequests(['batch_cr' => $url], 6.5);
            if (($resp['batch_cr']['status'] ?? 0) === 200) {
                $json = json_decode($resp['batch_cr']['body'], true);
                $items = $json['message']['items'] ?? [];
                if (is_array($items)) {
                    foreach ($items as $it) {
                        $d = trim((string) ($it['DOI'] ?? ''));
                        if ($d === '') {
                            continue;
                        }
                        $yr = (string) ($it['issued']['date-parts'][0][0] ?? '');
                        $verified[strtolower($d)] = [
                            'doi' => $d,
                            'title' => trim(strip_tags((string) ($it['title'][0] ?? ''))),
                            'firstAuthor' => trim((string) ($it['author'][0]['family'] ?? '')),
                            'year' => preg_match('/^\d{4}$/', $yr) ? $yr : '',
                        ];
                    }
                }
            }
        }

        return $verified;
    }

    private function batchLookupPubmedByDois(array $lowerDois): array
    {
        $doiToPmid = [];
        if (empty($lowerDois)) {
            return $doiToPmid;
        }

        foreach (array_chunk($lowerDois, 20) as $chunk) {
            $clauses = array_map(static fn (string $d): string => '"' . str_replace('"', '', $d) . '"[AID]', $chunk);
            $term = implode(' OR ', $clauses);
            $searchUrl = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi?db=pubmed&retmode=json&retmax=50&term=' . rawurlencode($term);
            $searchResp = $this->runConcurrentGetRequests(['esearch' => $searchUrl], 5.5);
            if (($searchResp['esearch']['status'] ?? 0) !== 200) {
                continue;
            }
            $sJson = json_decode($searchResp['esearch']['body'], true);
            $idList = $sJson['esearchresult']['idlist'] ?? [];
            if (!is_array($idList) || empty($idList)) {
                continue;
            }

            $cleanIds = array_values(array_filter(array_map(static fn ($v): string => preg_replace('/\D/', '', (string) $v) ?? '', $idList)));
            if (empty($cleanIds)) {
                continue;
            }

            $sumUrl = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi?db=pubmed&retmode=json&id=' . implode(',', $cleanIds);
            $sumResp = $this->runConcurrentGetRequests(['esummary' => $sumUrl], 5.5);
            if (($sumResp['esummary']['status'] ?? 0) !== 200) {
                continue;
            }
            $sumJson = json_decode($sumResp['esummary']['body'], true);
            $resultBlock = $sumJson['result'] ?? [];
            if (!is_array($resultBlock)) {
                continue;
            }
            foreach ($cleanIds as $pmid) {
                $doc = $resultBlock[$pmid] ?? null;
                if (!is_array($doc) || empty($doc['articleids']) || !is_array($doc['articleids'])) {
                    continue;
                }
                $pmTitle = rtrim(trim(strip_tags((string) ($doc['title'] ?? ''))), '.');
                foreach ($doc['articleids'] as $aid) {
                    if (strtolower((string) ($aid['idtype'] ?? '')) === 'doi' && !empty($aid['value'])) {
                        $doiToPmid[strtolower(trim((string) $aid['value']))] = [
                            'pmid' => $pmid,
                            'title' => $pmTitle,
                        ];
                    }
                }
            }
        }

        return $doiToPmid;
    }

    private function lookupPubmedByExactTitles(array &$parsedList, array $candidatesByIdx): void
    {
        $reqs = [];
        foreach ($candidatesByIdx as $idx => $title) {
            $reqs[$idx] = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi?db=pubmed&retmode=json&retmax=2&field=title&term=' . rawurlencode('"' . $title . '"');
        }
        $resps = $this->runConcurrentGetRequests($reqs, 4.0);
        $foundPmidsByIdx = [];
        $allPmids = [];
        foreach ($resps as $idx => $r) {
            if ($r['status'] !== 200) {
                continue;
            }
            $j = json_decode($r['body'], true);
            $ids = $j['esearchresult']['idlist'] ?? [];
            if (is_array($ids) && !empty($ids[0])) {
                $pid = preg_replace('/\D/', '', (string) $ids[0]) ?? '';
                if ($pid !== '') {
                    $foundPmidsByIdx[$idx] = $pid;
                    $allPmids[] = $pid;
                }
            }
        }

        if (empty($allPmids)) {
            return;
        }

        $sumUrl = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esummary.fcgi?db=pubmed&retmode=json&id=' . implode(',', array_unique($allPmids));
        $sumResp = $this->runConcurrentGetRequests(['sum' => $sumUrl], 4.5);
        if (($sumResp['sum']['status'] ?? 0) !== 200) {
            return;
        }
        $sumJson = json_decode($sumResp['sum']['body'], true);
        $resMap = $sumJson['result'] ?? [];

        foreach ($foundPmidsByIdx as $idx => $pid) {
            $doc = $resMap[$pid] ?? null;
            if (!is_array($doc)) {
                continue;
            }
            $pmTitle = trim(strip_tags((string) ($doc['title'] ?? '')));
            $pmYear = '';
            if (preg_match('/\b(19\d{2}|20\d{2})\b/', (string) ($doc['pubdate'] ?? ''), $ym)) {
                $pmYear = $ym[1];
            }
            if ($parsedList[$idx]['year'] !== '' && $pmYear !== '' && abs((int) $parsedList[$idx]['year'] - (int) $pmYear) > 1) {
                continue;
            }
            if ($this->isStrictTitleMatch($parsedList[$idx]['title'], $pmTitle, $parsedList[$idx]['normFull'])) {
                $parsedList[$idx]['pmid'] = $pid;
            }
        }
    }

    private function matchGarudaDocumentId(string $html, array $info): string
    {
        if (!preg_match_all('/<div\s+class="article-item"[^>]*>(.*?)<p\s+class="action-article"/isu', $html, $blocks, PREG_SET_ORDER)) {
            return '';
        }

        foreach (array_slice($blocks, 0, 5) as $blk) {
            $snippet = $blk[1];
            if (!preg_match('/<a[^>]*href="\/documents\/detail\/(\d+)"[^>]*>(.*?)<\/a>/isu', $snippet, $tm)) {
                continue;
            }
            $docId = $tm[1];
            $rawTitle = html_entity_decode(strip_tags($tm[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $cleanTitle = trim(preg_replace('/\s+/u', ' ', $rawTitle) ?? '');
            if ($cleanTitle === '') {
                continue;
            }

            if ($info['year'] !== '' && preg_match_all('/\b(19[6-9]\d|20[0-3]\d)\b/', strip_tags($snippet), $yMatches) && !empty($yMatches[1])) {
                $yearOk = false;
                foreach ($yMatches[1] as $candY) {
                    if (abs((int) $info['year'] - (int) $candY) <= 1) {
                        $yearOk = true;
                        break;
                    }
                }
                if (!$yearOk) {
                    continue;
                }
            }

            if (!$info['isInstitutional'] && $info['firstAuthor'] !== '') {
                $authorPlain = strtolower(html_entity_decode(strip_tags($snippet), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $surnameNeedle = strtolower(trim($info['firstAuthor']));
                if (mb_strlen($surnameNeedle, 'UTF-8') >= 3 && !str_contains($authorPlain, $surnameNeedle)) {
                    continue;
                }
            }

            if ($this->isStrictTitleMatch($info['title'], $cleanTitle, $info['normFull'])) {
                return $docId;
            }
        }

        return '';
    }

    private function normalizeTitleTokens(string $text): array
    {
        $clean = mb_strtolower(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $clean) ?? '';
        $stop = ['in', 'on', 'of', 'to', 'at', 'by', 'an', 'or', 'as', 'the', 'and', 'for', 'di', 'ke', 'dan', 'yang'];
        $tokens = [];
        foreach (preg_split('/\s+/u', trim($clean)) ?: [] as $w) {
            if ($w === '' || mb_strlen($w, 'UTF-8') < 2) {
                continue;
            }
            if (in_array($w, $stop, true)) {
                continue;
            }
            $tokens[] = $w;
        }
        return $tokens;
    }

    private function isStrictTitleMatch(string $expectedTitle, string $candidateTitle, string $normFullCitation = ''): bool
    {
        $expTokens = $this->normalizeTitleTokens($expectedTitle);
        $candTokens = $this->normalizeTitleTokens($candidateTitle);
        if (count($expTokens) < 3 || count($candTokens) < 3) {
            return false;
        }

        $expStr = implode(' ', $expTokens);
        $candStr = implode(' ', $candTokens);
        if ($expStr === $candStr) {
            return true;
        }

        if (count($expTokens) >= 5 && (str_starts_with($candStr, $expStr . ' ') || str_ends_with($candStr, ' ' . $expStr))) {
            return true;
        }

        $expUnique = array_values(array_unique($expTokens));
        $candUnique = array_values(array_unique($candTokens));
        $common = array_intersect($expUnique, $candUnique);
        $dice = (2.0 * count($common)) / (count($expUnique) + count($candUnique));
        if ($dice >= 0.86) {
            return true;
        }

        if (count($candTokens) >= 5 && mb_strlen($candStr, 'UTF-8') >= 28 && $normFullCitation !== '' && str_contains($normFullCitation, $candStr)) {
            return true;
        }

        return false;
    }

    private function authorSurnameMatches(string $expectedAuthor, string $candFamily, string $normFullCitation): bool
    {
        $a = strtolower(preg_replace('/[^\p{L}]/u', '', $expectedAuthor) ?? '');
        $b = strtolower(preg_replace('/[^\p{L}]/u', '', $candFamily) ?? '');
        if ($a === '' || $b === '') {
            return true;
        }
        if ($a === $b || str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }
        return mb_strlen($b, 'UTF-8') >= 3 && str_contains($normFullCitation, strtolower($candFamily));
    }

    private function isMajorInternationalPublisherDoi(string $doi): bool
    {
        return (bool) preg_match('/^10\.(1001|1002|1007|1016|1021|1038|1056|1080|1093|1097|1101|1111|1126|1136|1177|1186|1200|1371|1542|2147|2196|3389|3390|4103|7717|7759)\//i', $doi);
    }

    private function isIndonesianDoiPrefix(string $doi): bool
    {
        return (bool) preg_match('/^10\.(12928|14710|15294|18510|20473|20884|21109|21776|22146|22435|23887|24198|24843|25077|26555|26714|29313|30597|30604|30787|31983|32807|33024|33086|33490|33860|35451|35842|36565|36590|37341|47560|5220|54259|55606)\//i', $doi);
    }

    private function runConcurrentGetRequests(array $urlMap, float $timeoutSec = 4.2): array
    {
        if (empty($urlMap)) {
            return [];
        }
        $results = [];
        try {
            $httpClient = Application::get()->getHttpClient();
            $reqOpts = [
                'timeout' => $timeoutSec,
                'connect_timeout' => 2.5,
                'http_errors' => false,
                'headers' => [
                    'User-Agent' => 'KisiBerkelanjutanOJS/3.5 (https://kisiberkelanjutan.com; mailto:info@kisiberkelanjutan.com)',
                    'Accept' => 'application/json, text/html;q=0.9, */*;q=0.8',
                ],
            ];
            if (method_exists($httpClient, 'getAsync') && class_exists(\GuzzleHttp\Promise\Utils::class)) {
                foreach (array_chunk($urlMap, 6, true) as $batch) {
                    $promises = [];
                    foreach ($batch as $k => $url) {
                        $promises[$k] = $httpClient->getAsync($url, $reqOpts);
                    }
                    $settled = \GuzzleHttp\Promise\Utils::settle($promises)->wait();
                    foreach ($settled as $k => $outcome) {
                        if (($outcome['state'] ?? '') === 'fulfilled' && isset($outcome['value'])) {
                            $resp = $outcome['value'];
                            $results[$k] = [
                                'status' => (int) $resp->getStatusCode(),
                                'body' => (string) $resp->getBody(),
                            ];
                        }
                    }
                }
                return $results;
            }
            foreach ($urlMap as $k => $url) {
                try {
                    $resp = $httpClient->request('GET', $url, $reqOpts);
                    $results[$k] = [
                        'status' => (int) $resp->getStatusCode(),
                        'body' => (string) $resp->getBody(),
                    ];
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
        }

        return $results;
    }
}

class SmkDocsViewerHandler extends \APP\handler\Handler
{
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const R_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const V_NS = 'urn:schemas-microsoft-com:vml';
    private const A_NS = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    public $_isBackendPage = true;

    private SmkThemePlugin $plugin;

    public function __construct(SmkThemePlugin $plugin)
    {
        parent::__construct();
        $this->plugin = $plugin;

        $allowedRoles = [
            \PKP\security\Role::ROLE_ID_SITE_ADMIN,
            \PKP\security\Role::ROLE_ID_MANAGER,
            \PKP\security\Role::ROLE_ID_SUB_EDITOR,
        ];
        $this->addRoleAssignment($allowedRoles, [
            'listFiles',
            'viewFile',
            'streamPdf',
        ]);
    }

    public function authorize($request, &$args, $roleAssignments): bool
    {
        $allowedRoles = [
            \PKP\security\Role::ROLE_ID_SITE_ADMIN,
            \PKP\security\Role::ROLE_ID_MANAGER,
            \PKP\security\Role::ROLE_ID_SUB_EDITOR,
        ];
        $this->addPolicy(new \PKP\security\authorization\ContextAccessPolicy($request, $roleAssignments));
        $this->addPolicy(new \PKP\security\authorization\RoleBasedHandlerOperationPolicy(
            $request,
            $allowedRoles,
            ['listFiles', 'viewFile', 'streamPdf']
        ));

        return parent::authorize($request, $args, $roleAssignments);
    }

    public function listFiles($args, $request): void
    {
        $context = $request->getContext();
        if (!$context || !$this->plugin->isEditorialUser($request, (int) $context->getId())) {
            $this->sendJson(['ok' => false, 'error' => 'Akses ditolak: hanya tersedia bagi editor.'], 403);
            return;
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $activeStageId = (int) $request->getUserVar('stageId');
        if ($submissionId <= 0) {
            $this->sendJson(['ok' => false, 'error' => 'Parameter submissionId tidak valid.'], 400);
            return;
        }

        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== (int) $context->getId()) {
            $this->sendJson(['ok' => false, 'error' => 'Naskah tidak ditemukan pada jurnal ini.'], 404);
            return;
        }

        $allowedStages = $this->getViewableFileStages();
        $files = [];
        try {
            $subFiles = Repo::submissionFile()->getCollector()
                ->filterBySubmissionIds([$submissionId])
                ->getMany();

            foreach ($subFiles as $sf) {
                $fileStage = (int) $sf->getData('fileStage');
                if (!in_array($fileStage, $allowedStages, true)) {
                    continue;
                }
                $resolved = $this->resolveSubmissionFileDetails($sf);
                $ext = strtolower((string) pathinfo($resolved['name'] !== '' ? $resolved['name'] : $resolved['rel_path'], PATHINFO_EXTENSION));
                $files[] = [
                    'id' => (int) $sf->getId(),
                    'name' => $resolved['name'] !== '' ? $resolved['name'] : ('File #' . (int) $sf->getId()),
                    'ext' => $ext,
                    'stage' => $fileStage,
                    'stageLabel' => $this->resolveFileStageLabel($fileStage),
                    'priority' => $this->scoreFilePriority($fileStage, $activeStageId, $ext),
                ];
            }

            usort($files, static function (array $a, array $b): int {
                if ($a['priority'] !== $b['priority']) {
                    return $b['priority'] <=> $a['priority'];
                }
                return $b['id'] <=> $a['id'];
            });
        } catch (\Throwable $e) {
            $this->sendJson(['ok' => false, 'error' => 'Gagal membaca daftar file: ' . $e->getMessage()], 500);
            return;
        }

        $this->sendJson([
            'ok' => true,
            'submissionId' => $submissionId,
            'files' => $files,
        ]);
    }

    public function viewFile($args, $request): void
    {
        $context = $request->getContext();
        if (!$context || !$this->plugin->isEditorialUser($request, (int) $context->getId())) {
            $this->sendJson(['ok' => false, 'error' => 'Akses ditolak: hanya tersedia bagi editor.'], 403);
            return;
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $submissionFileId = (int) $request->getUserVar('submissionFileId');
        if ($submissionId <= 0 || $submissionFileId <= 0) {
            $this->sendJson(['ok' => false, 'error' => 'Parameter file tidak valid.'], 400);
            return;
        }

        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== (int) $context->getId()) {
            $this->sendJson(['ok' => false, 'error' => 'Naskah tidak ditemukan.'], 404);
            return;
        }

        $sf = Repo::submissionFile()->get($submissionFileId);
        if (!$sf || (int) $sf->getData('submissionId') !== $submissionId) {
            $this->sendJson(['ok' => false, 'error' => 'File naskah tidak ditemukan.'], 404);
            return;
        }

        if (!in_array((int) $sf->getData('fileStage'), $this->getViewableFileStages(), true)) {
            $this->sendJson(['ok' => false, 'error' => 'File ini berada di luar tahapan Submission/Review.'], 403);
            return;
        }

        $details = $this->resolveSubmissionFileDetails($sf);
        $name = $details['name'] !== '' ? $details['name'] : ('file_' . $submissionFileId);
        $ext = strtolower((string) pathinfo($name !== '' ? $name : $details['rel_path'], PATHINFO_EXTENSION));
        $mime = strtolower($details['mimetype']);

        if ($ext === 'pdf' || str_contains($mime, 'pdf')) {
            $dispatcher = $request->getDispatcher();
            $streamUrl = $dispatcher->url(
                $request,
                PKPApplication::ROUTE_PAGE,
                $context->getPath(),
                'kisiDocsViewer',
                'streamPdf',
                null,
                ['submissionId' => $submissionId, 'submissionFileId' => $submissionFileId]
            );
            $this->sendJson([
                'ok' => true,
                'kind' => 'pdf',
                'name' => $name,
                'streamUrl' => $streamUrl,
            ]);
            return;
        }

        $localSource = $this->acquireLocalReadableFile($details);
        if ($localSource['path'] === '') {
            $this->sendJson(['ok' => false, 'error' => 'Berkas fisik naskah tidak ditemukan di server OJS.'], 404);
            return;
        }

        try {
            if ($ext === 'docx' || str_contains($mime, 'wordprocessingml')) {
                $rendered = $this->renderDocxToCleanHtml($localSource['path']);
                $this->sendJson([
                    'ok' => true,
                    'kind' => 'html',
                    'name' => $name,
                    'html' => $rendered['html'],
                    'meta' => $rendered['meta'],
                ]);
                return;
            }

            if ($ext === 'odt' || str_contains($mime, 'opendocument.text')) {
                $rendered = $this->renderOdtToCleanHtml($localSource['path']);
                $this->sendJson([
                    'ok' => true,
                    'kind' => 'html',
                    'name' => $name,
                    'html' => $rendered['html'],
                    'meta' => $rendered['meta'],
                ]);
                return;
            }

            if (in_array($ext, ['txt', 'csv', 'md', 'tsv'], true) || str_starts_with($mime, 'text/')) {
                $fp = @fopen($localSource['path'], 'rb');
                $raw = $fp ? (string) fread($fp, 1500000) : '';
                if ($fp) {
                    fclose($fp);
                }
                $this->sendJson([
                    'ok' => true,
                    'kind' => 'text',
                    'name' => $name,
                    'text' => $raw,
                ]);
                return;
            }

            $this->sendJson([
                'ok' => true,
                'kind' => 'unsupported',
                'name' => $name,
                'message' => 'Format file (' . ($ext !== '' ? '.' . $ext : 'biner') . ') belum mendukung pratinjau isi langsung di browser. Gunakan file .docx, .odt, .txt, atau .pdf.',
            ]);
        } catch (\Throwable $e) {
            $this->sendJson(['ok' => false, 'error' => 'Gagal memproses isi naskah: ' . $e->getMessage()], 500);
        } finally {
            if ($localSource['is_temp'] && is_file($localSource['path'])) {
                @unlink($localSource['path']);
            }
        }
    }

    public function streamPdf($args, $request): void
    {
        $context = $request->getContext();
        if (!$context || !$this->plugin->isEditorialUser($request, (int) $context->getId())) {
            http_response_code(403);
            exit;
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $submissionFileId = (int) $request->getUserVar('submissionFileId');
        $submission = $submissionId > 0 ? Repo::submission()->get($submissionId) : null;
        $sf = $submissionFileId > 0 ? Repo::submissionFile()->get($submissionFileId) : null;

        if (
            !$submission
            || (int) $submission->getData('contextId') !== (int) $context->getId()
            || !$sf
            || (int) $sf->getData('submissionId') !== $submissionId
            || !in_array((int) $sf->getData('fileStage'), $this->getViewableFileStages(), true)
        ) {
            http_response_code(404);
            exit;
        }

        $details = $this->resolveSubmissionFileDetails($sf);
        $localSource = $this->acquireLocalReadableFile($details);
        if ($localSource['path'] === '' || !is_file($localSource['path'])) {
            http_response_code(404);
            exit;
        }

        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) ($details['name'] ?: 'manuscript.pdf')) ?: 'manuscript.pdf';
        if (!headers_sent()) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $safeName . '"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store, no-cache, must-revalidate');
            header('Content-Length: ' . (string) filesize($localSource['path']));
        }

        $fp = @fopen($localSource['path'], 'rb');
        if ($fp) {
            fpassthru($fp);
            fclose($fp);
        }

        if ($localSource['is_temp'] && is_file($localSource['path'])) {
            @unlink($localSource['path']);
        }
        exit;
    }

    private function getViewableFileStages(): array
    {
        $stages = [
            SubmissionFile::SUBMISSION_FILE_SUBMISSION,
            SubmissionFile::SUBMISSION_FILE_REVIEW_FILE,
            SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT,
            SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION,
        ];
        if (defined('PKP\submissionFile\SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE')) {
            $stages[] = SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE;
        }
        if (defined('PKP\submissionFile\SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION')) {
            $stages[] = SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION;
        }
        return $stages;
    }

    private function resolveFileStageLabel(int $stage): string
    {
        if ($stage === SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION) {
            return 'Revisi Penulis';
        }
        if ($stage === SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT) {
            return 'Lampiran Review';
        }
        if ($stage === SubmissionFile::SUBMISSION_FILE_REVIEW_FILE) {
            return 'File Review';
        }
        if (defined('PKP\submissionFile\SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION') && $stage === SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION) {
            return 'Revisi Internal';
        }
        if (defined('PKP\submissionFile\SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE') && $stage === SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE) {
            return 'Review Internal';
        }
        return 'Submission';
    }

    private function scoreFilePriority(int $fileStage, int $activeStageId, string $ext): int
    {
        $reviewStageConst = defined('WORKFLOW_STAGE_ID_EXTERNAL_REVIEW') ? (int) WORKFLOW_STAGE_ID_EXTERNAL_REVIEW : 3;
        $score = 0;

        if ($activeStageId === $reviewStageConst) {
            if ($fileStage === SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION) {
                $score += 40;
            } elseif ($fileStage === SubmissionFile::SUBMISSION_FILE_REVIEW_FILE) {
                $score += 30;
            } elseif ($fileStage === SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT) {
                $score += 20;
            } elseif ($fileStage === SubmissionFile::SUBMISSION_FILE_SUBMISSION) {
                $score += 10;
            }
        } else {
            if ($fileStage === SubmissionFile::SUBMISSION_FILE_SUBMISSION) {
                $score += 40;
            } else {
                $score += 10;
            }
        }

        if (in_array($ext, ['docx', 'pdf', 'odt', 'txt'], true)) {
            $score += 100;
        }

        return $score;
    }

    private function resolveSubmissionFileDetails($sf): array
    {
        $relPath = (string) ($sf->getData('path') ?? '');
        $mime = (string) ($sf->getData('mimetype') ?? '');
        $fileId = (int) $sf->getData('fileId');
        $name = (string) ($sf->getLocalizedData('name') ?: ($relPath !== '' ? basename($relPath) : ''));

        if (($relPath === '' || $mime === '') && $fileId > 0 && function_exists('app')) {
            try {
                $fileSvc = app()->get('file');
                if ($fileSvc && method_exists($fileSvc, 'get')) {
                    $fObj = $fileSvc->get($fileId);
                    if ($fObj) {
                        if ($relPath === '' && !empty($fObj->path)) {
                            $relPath = (string) $fObj->path;
                        }
                        if ($mime === '' && !empty($fObj->mimetype)) {
                            $mime = (string) $fObj->mimetype;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }

        $filesDir = rtrim((string) \PKP\config\Config::getVar('files', 'files_dir'), '/\\');
        $absPath = '';
        if ($relPath !== '' && $filesDir !== '') {
            $realBase = realpath($filesDir);
            $candidate = realpath($filesDir . DIRECTORY_SEPARATOR . ltrim($relPath, '/\\'));
            if ($realBase !== false && $candidate !== false && str_starts_with($candidate, $realBase . DIRECTORY_SEPARATOR) && is_file($candidate)) {
                $absPath = $candidate;
            }
        }

        return [
            'name' => $name,
            'rel_path' => $relPath,
            'abs_path' => $absPath,
            'mimetype' => $mime,
        ];
    }

    private function acquireLocalReadableFile(array $details): array
    {
        if ($details['abs_path'] !== '' && is_file($details['abs_path'])) {
            return ['path' => $details['abs_path'], 'is_temp' => false];
        }

        if ($details['rel_path'] !== '' && function_exists('app')) {
            try {
                $fileSvc = app()->get('file');
                if ($fileSvc && isset($fileSvc->fs) && method_exists($fileSvc->fs, 'readStream')) {
                    $stream = $fileSvc->fs->readStream($details['rel_path']);
                    if (is_resource($stream)) {
                        $tmpPath = tempnam(sys_get_temp_dir(), 'kdv_');
                        if ($tmpPath !== false) {
                            $dst = @fopen($tmpPath, 'wb');
                            if ($dst) {
                                stream_copy_to_stream($stream, $dst);
                                fclose($dst);
                                fclose($stream);
                                return ['path' => $tmpPath, 'is_temp' => true];
                            }
                            @unlink($tmpPath);
                        }
                        fclose($stream);
                    }
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }

        return ['path' => '', 'is_temp' => false];
    }

    private function renderDocxToCleanHtml(string $docxPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Ekstensi PHP ZipArchive tidak tersedia di server.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($docxPath, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('File .docx tidak dapat dibuka sebagai arsip ZIP yang valid.');
        }

        try {
            $docXml = $zip->getFromName('word/document.xml');
            if (!is_string($docXml) || trim($docXml) === '') {
                throw new \RuntimeException('Isi dokumen word/document.xml tidak ditemukan.');
            }

            $relsMap = $this->parseDocxRels($zip);
            $styleHeadings = $this->parseDocxHeadingStyles($zip);

            $dom = new \DOMDocument();
            if (!$dom->loadXML($docXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new \RuntimeException('Struktur XML dokumen .docx tidak valid.');
            }

            $xpath = new \DOMXPath($dom);
            $xpath->registerNamespace('w', self::W_NS);
            $xpath->registerNamespace('r', self::R_NS);
            $xpath->registerNamespace('v', self::V_NS);
            $xpath->registerNamespace('a', self::A_NS);

            $bodyNode = $xpath->query('/w:document/w:body')->item(0);
            if (!$bodyNode) {
                throw new \RuntimeException('Bagian isi (w:body) tidak ditemukan.');
            }

            $stats = ['words' => 0, 'paragraphs' => 0, 'tables' => 0, 'images' => 0];
            $htmlParts = [];
            $this->collectDocxContainerChildren($bodyNode, $xpath, $relsMap, $styleHeadings, $htmlParts, $stats);

            if (empty($htmlParts)) {
                $htmlParts[] = '<p><em>Dokumen tidak memiliki konten teks atau tabel yang dapat ditampilkan.</em></p>';
            }

            return [
                'html' => implode("\n", $htmlParts),
                'meta' => $stats,
            ];
        } finally {
            $zip->close();
        }
    }

    private function parseDocxRels(\ZipArchive $zip): array
    {
        $rels = [];
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
        if (!is_string($relsXml) || trim($relsXml) === '') {
            return $rels;
        }

        $dom = new \DOMDocument();
        if (!$dom->loadXML($relsXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return $rels;
        }

        $allowedImageMimes = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
        ];

        $nodes = $dom->getElementsByTagName('Relationship');
        foreach ($nodes as $node) {
            if (!($node instanceof \DOMElement)) {
                continue;
            }
            $id = $node->getAttribute('Id');
            $type = $node->getAttribute('Type');
            $target = $node->getAttribute('Target');
            $mode = $node->getAttribute('TargetMode');
            if ($id === '' || $target === '') {
                continue;
            }

            if (strcasecmp($mode, 'External') === 0 || str_contains($type, '/hyperlink')) {
                if (preg_match('/^(https?:\/\/|mailto:)/i', $target)) {
                    $rels[$id] = ['kind' => 'link', 'href' => $target];
                }
                continue;
            }

            if (str_contains($type, '/image')) {
                $cleanRel = ltrim(str_replace('\\', '/', $target), '/');
                if (!str_starts_with($cleanRel, 'word/')) {
                    $cleanRel = 'word/' . ltrim($cleanRel, './');
                }
                if (str_contains($cleanRel, '..')) {
                    continue;
                }
                $ext = strtolower((string) pathinfo($cleanRel, PATHINFO_EXTENSION));
                if (!isset($allowedImageMimes[$ext])) {
                    continue;
                }
                $bytes = $zip->getFromName($cleanRel);
                if (is_string($bytes) && $bytes !== '' && strlen($bytes) <= 4500000) {
                    $rels[$id] = [
                        'kind' => 'image',
                        'dataUri' => 'data:' . $allowedImageMimes[$ext] . ';base64,' . base64_encode($bytes),
                    ];
                }
            }
        }

        return $rels;
    }

    private function parseDocxHeadingStyles(\ZipArchive $zip): array
    {
        $map = [];
        $stylesXml = $zip->getFromName('word/styles.xml');
        if (!is_string($stylesXml) || trim($stylesXml) === '') {
            return $map;
        }

        $dom = new \DOMDocument();
        if (!$dom->loadXML($stylesXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return $map;
        }

        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('w', self::W_NS);
        foreach ($xp->query('//w:style') as $st) {
            if (!($st instanceof \DOMElement)) {
                continue;
            }
            $styleId = $st->getAttributeNS(self::W_NS, 'styleId') ?: $st->getAttribute('w:styleId');
            if ($styleId === '') {
                continue;
            }
            $nameNode = $xp->query('w:name', $st)->item(0);
            $nameVal = $nameNode instanceof \DOMElement ? strtolower($nameNode->getAttributeNS(self::W_NS, 'val') ?: $nameNode->getAttribute('w:val')) : '';
            $outNode = $xp->query('w:pPr/w:outlineLvl', $st)->item(0);
            if ($outNode instanceof \DOMElement) {
                $lvl = (int) ($outNode->getAttributeNS(self::W_NS, 'val') ?: $outNode->getAttribute('w:val'));
                $map[$styleId] = max(1, min(4, $lvl + 1));
            } elseif (preg_match('/^heading\s*([1-4])$/', $nameVal, $m)) {
                $map[$styleId] = (int) $m[1];
            } elseif ($nameVal === 'title') {
                $map[$styleId] = 1;
            } elseif ($nameVal === 'subtitle') {
                $map[$styleId] = 2;
            }
        }

        return $map;
    }

    private function collectDocxContainerChildren(\DOMNode $container, \DOMXPath $xpath, array $relsMap, array $styleHeadings, array &$htmlParts, array &$stats): void
    {
        foreach ($container->childNodes as $child) {
            if (!($child instanceof \DOMElement) || $child->namespaceURI !== self::W_NS) {
                continue;
            }
            if ($child->localName === 'p') {
                $pHtml = $this->renderDocxParagraph($child, $xpath, $relsMap, $styleHeadings, $stats);
                if ($pHtml !== '') {
                    $htmlParts[] = $pHtml;
                }
            } elseif ($child->localName === 'tbl') {
                $tHtml = $this->renderDocxTable($child, $xpath, $relsMap, $styleHeadings, $stats);
                if ($tHtml !== '') {
                    $htmlParts[] = $tHtml;
                }
            } elseif ($child->localName === 'sdt') {
                $sdtContent = $xpath->query('w:sdtContent', $child)->item(0);
                if ($sdtContent) {
                    $this->collectDocxContainerChildren($sdtContent, $xpath, $relsMap, $styleHeadings, $htmlParts, $stats);
                }
            }
        }
    }

    private function renderDocxParagraph(\DOMElement $pNode, \DOMXPath $xpath, array $relsMap, array $styleHeadings, array &$stats, bool $inTable = false): string
    {
        $inlineHtml = $this->renderDocxParagraphInner($pNode, $xpath, $relsMap, $stats);
        $plain = trim(html_entity_decode(strip_tags($inlineHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $hasImg = str_contains($inlineHtml, '<img ');

        if ($plain === '' && !$hasImg) {
            return '';
        }

        if ($plain !== '') {
            $words = preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);
            $stats['words'] += is_array($words) ? count($words) : 0;
            if (!$inTable) {
                $stats['paragraphs']++;
            }
        }

        $pStyleNode = $xpath->query('w:pPr/w:pStyle', $pNode)->item(0);
        $styleId = $pStyleNode instanceof \DOMElement ? ($pStyleNode->getAttributeNS(self::W_NS, 'val') ?: $pStyleNode->getAttribute('w:val')) : '';
        $headingLvl = $styleHeadings[$styleId] ?? 0;
        if ($headingLvl === 0 && preg_match('/^Heading([1-4])$/i', $styleId, $hm)) {
            $headingLvl = (int) $hm[1];
        }

        if (!$inTable && $headingLvl >= 1 && $headingLvl <= 4 && !$hasImg) {
            return '<h' . $headingLvl . '>' . $inlineHtml . '</h' . $headingLvl . '>';
        }

        $classes = [];
        $jcNode = $xpath->query('w:pPr/w:jc', $pNode)->item(0);
        if ($jcNode instanceof \DOMElement) {
            $jc = strtolower($jcNode->getAttributeNS(self::W_NS, 'val') ?: $jcNode->getAttribute('w:val'));
            if (in_array($jc, ['center', 'right'], true)) {
                $classes[] = 'kdv-align-' . $jc;
            } elseif ($jc === 'both') {
                $classes[] = 'kdv-align-justify';
            }
        }

        $isList = $xpath->query('w:pPr/w:numPr', $pNode)->length > 0;
        if ($isList && !$inTable) {
            $classes[] = 'kdv-list-item';
        }

        $clsAttr = !empty($classes) ? ' class="' . implode(' ', $classes) . '"' : '';
        return '<p' . $clsAttr . '>' . $inlineHtml . '</p>';
    }

    private function renderDocxParagraphInner(\DOMNode $parentNode, \DOMXPath $xpath, array $relsMap, array &$stats): string
    {
        $out = '';
        foreach ($parentNode->childNodes as $child) {
            if (!($child instanceof \DOMElement)) {
                continue;
            }
            if ($child->namespaceURI === self::W_NS && $child->localName === 'r') {
                $out .= $this->renderDocxRun($child, $xpath, $relsMap, $stats);
            } elseif ($child->namespaceURI === self::W_NS && $child->localName === 'hyperlink') {
                $rId = $child->getAttributeNS(self::R_NS, 'id') ?: $child->getAttribute('r:id');
                $inner = $this->renderDocxParagraphInner($child, $xpath, $relsMap, $stats);
                if ($rId !== '' && isset($relsMap[$rId]) && $relsMap[$rId]['kind'] === 'link') {
                    $href = htmlspecialchars($relsMap[$rId]['href'], ENT_QUOTES, 'UTF-8');
                    $out .= '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . $inner . '</a>';
                } else {
                    $out .= $inner;
                }
            } elseif ($child->localName === 'oMath' || $child->localName === 'oMathPara') {
                $mathTxt = trim((string) $child->textContent);
                if ($mathTxt !== '') {
                    $out .= '<code>' . htmlspecialchars($mathTxt, ENT_QUOTES, 'UTF-8') . '</code>';
                }
            } elseif ($child->namespaceURI === self::W_NS && in_array($child->localName, ['ins', 'smartTag'], true)) {
                $out .= $this->renderDocxParagraphInner($child, $xpath, $relsMap, $stats);
            }
        }
        return $out;
    }

    private function renderDocxRun(\DOMElement $runNode, \DOMXPath $xpath, array $relsMap, array &$stats): string
    {
        $textBuf = '';
        foreach ($runNode->childNodes as $rc) {
            if (!($rc instanceof \DOMElement)) {
                continue;
            }
            if ($rc->namespaceURI === self::W_NS) {
                if ($rc->localName === 't') {
                    $textBuf .= htmlspecialchars($rc->textContent, ENT_QUOTES, 'UTF-8');
                } elseif ($rc->localName === 'tab') {
                    $textBuf .= '&emsp;';
                } elseif ($rc->localName === 'br' || $rc->localName === 'cr') {
                    $textBuf .= '<br>';
                } elseif ($rc->localName === 'drawing' || $rc->localName === 'pict') {
                    foreach ($xpath->query('.//a:blip | .//v:imagedata', $rc) as $imgNode) {
                        if (!($imgNode instanceof \DOMElement)) {
                            continue;
                        }
                        $rId = $imgNode->getAttributeNS(self::R_NS, 'embed')
                            ?: $imgNode->getAttributeNS(self::R_NS, 'id')
                            ?: $imgNode->getAttribute('r:embed')
                            ?: $imgNode->getAttribute('r:id');
                        if ($rId !== '' && isset($relsMap[$rId]) && $relsMap[$rId]['kind'] === 'image') {
                            $stats['images']++;
                            $textBuf .= '<img class="kdv-doc-img" loading="lazy" alt="Gambar Naskah" src="' . htmlspecialchars($relsMap[$rId]['dataUri'], ENT_QUOTES, 'UTF-8') . '">';
                        }
                    }
                }
            }
        }

        if ($textBuf === '') {
            return '';
        }

        $rPr = $xpath->query('w:rPr', $runNode)->item(0);
        if (!($rPr instanceof \DOMElement) || str_contains($textBuf, '<img ')) {
            return $textBuf;
        }

        $hasFlag = static function (\DOMXPath $xp, \DOMElement $pr, string $tag): bool {
            $n = $xp->query('w:' . $tag, $pr)->item(0);
            if (!($n instanceof \DOMElement)) {
                return false;
            }
            $val = strtolower($n->getAttributeNS(self::W_NS, 'val') ?: $n->getAttribute('w:val'));
            return $val !== '0' && $val !== 'false' && $val !== 'none';
        };

        $vAlign = $xpath->query('w:vertAlign', $rPr)->item(0);
        if ($vAlign instanceof \DOMElement) {
            $vaVal = strtolower($vAlign->getAttributeNS(self::W_NS, 'val') ?: $vAlign->getAttribute('w:val'));
            if ($vaVal === 'superscript') {
                $textBuf = '<sup>' . $textBuf . '</sup>';
            } elseif ($vaVal === 'subscript') {
                $textBuf = '<sub>' . $textBuf . '</sub>';
            }
        }

        if ($hasFlag($xpath, $rPr, 'u')) {
            $textBuf = '<u>' . $textBuf . '</u>';
        }
        if ($hasFlag($xpath, $rPr, 'strike')) {
            $textBuf = '<del>' . $textBuf . '</del>';
        }
        if ($hasFlag($xpath, $rPr, 'i')) {
            $textBuf = '<em>' . $textBuf . '</em>';
        }
        if ($hasFlag($xpath, $rPr, 'b')) {
            $textBuf = '<strong>' . $textBuf . '</strong>';
        }

        return $textBuf;
    }

    private function renderDocxTable(\DOMElement $tblNode, \DOMXPath $xpath, array $relsMap, array $styleHeadings, array &$stats): string
    {
        $rows = $xpath->query('w:tr', $tblNode);
        if (!$rows || $rows->length === 0) {
            return '';
        }

        $stats['tables']++;
        $rowsHtml = [];
        foreach ($rows as $rowIdx => $rowNode) {
            if (!($rowNode instanceof \DOMElement)) {
                continue;
            }
            $isHeader = ($rowIdx === 0) || ($xpath->query('w:trPr/w:tblHeader', $rowNode)->length > 0);
            $cellTag = $isHeader ? 'th' : 'td';
            $cellsHtml = [];

            foreach ($xpath->query('w:tc', $rowNode) as $tcNode) {
                if (!($tcNode instanceof \DOMElement)) {
                    continue;
                }
                $spanAttr = '';
                $spanNode = $xpath->query('w:tcPr/w:gridSpan', $tcNode)->item(0);
                if ($spanNode instanceof \DOMElement) {
                    $spanVal = (int) ($spanNode->getAttributeNS(self::W_NS, 'val') ?: $spanNode->getAttribute('w:val'));
                    if ($spanVal > 1) {
                        $spanAttr = ' colspan="' . $spanVal . '"';
                    }
                }

                $cellInner = [];
                foreach ($xpath->query('w:p', $tcNode) as $cp) {
                    if ($cp instanceof \DOMElement) {
                        $cpHtml = $this->renderDocxParagraph($cp, $xpath, $relsMap, $styleHeadings, $stats, true);
                        if ($cpHtml !== '') {
                            $cellInner[] = $cpHtml;
                        }
                    }
                }
                $cellsHtml[] = '<' . $cellTag . $spanAttr . '>' . implode('', $cellInner) . '</' . $cellTag . '>';
            }

            if (!empty($cellsHtml)) {
                $rowsHtml[] = '<tr>' . implode('', $cellsHtml) . '</tr>';
            }
        }

        if (empty($rowsHtml)) {
            return '';
        }

        return '<div class="kdv-table-wrap"><table class="kdv-doc-table">' . implode("\n", $rowsHtml) . '</table></div>';
    }

    private function renderOdtToCleanHtml(string $odtPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Ekstensi PHP ZipArchive tidak tersedia.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($odtPath, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('File .odt tidak dapat dibuka.');
        }

        try {
            $xml = $zip->getFromName('content.xml');
            if (!is_string($xml) || trim($xml) === '') {
                throw new \RuntimeException('Konten dokumen .odt tidak ditemukan.');
            }

            $dom = new \DOMDocument();
            if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new \RuntimeException('Struktur XML dokumen .odt tidak valid.');
            }

            $stats = ['words' => 0, 'paragraphs' => 0, 'tables' => 0, 'images' => 0];
            $parts = [];
            $xp = new \DOMXPath($dom);
            foreach ($xp->query('//*[local-name()="text"]/*') as $node) {
                if (!($node instanceof \DOMElement)) {
                    continue;
                }
                $txt = trim((string) $node->textContent);
                if ($txt === '') {
                    continue;
                }
                $words = preg_split('/\s+/u', $txt, -1, PREG_SPLIT_NO_EMPTY);
                $stats['words'] += is_array($words) ? count($words) : 0;
                $stats['paragraphs']++;
                if ($node->localName === 'h') {
                    $parts[] = '<h2>' . htmlspecialchars($txt, ENT_QUOTES, 'UTF-8') . '</h2>';
                } elseif ($node->localName === 'p') {
                    $parts[] = '<p>' . htmlspecialchars($txt, ENT_QUOTES, 'UTF-8') . '</p>';
                }
            }

            return [
                'html' => !empty($parts) ? implode("\n", $parts) : '<p><em>Dokumen kosong.</em></p>',
                'meta' => $stats,
            ];
        } finally {
            $zip->close();
        }
    }

    private function sendJson(array $payload, int $statusCode = 200): void
    {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: private, no-store, no-cache, must-revalidate');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
