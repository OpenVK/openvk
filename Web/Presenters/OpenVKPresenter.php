<?php

declare(strict_types=1);

namespace openvk\Web\Presenters;

use Chandler\Signaling\SignalManager;
use Chandler\MVC\SimplePresenter;
use Chandler\Session\Session;
use Chandler\Security\Authenticator;
use Latte\Engine as TemplatingEngine;
use Nette\InvalidStateException as ISE;
use openvk\Web\Models\Entities\IP;
use openvk\Web\Themes\Themepacks;
use openvk\Web\Models\Repositories\{IPs, Users, Clubs, APITokens, Tickets, Reports, CurrentUser, Posts};
use openvk\Web\Util\Cache;
use openvk\Web\Util\IMBroker;
use openvk\Web\Util\ModerationContext;
use openvk\Web\Util\RateLimiter;
use WhichBrowser;

abstract class OpenVKPresenter extends SimplePresenter
{
    protected $banTolerant   = false;
    protected $activationTolerant = false;
    protected $deactivationTolerant = false;
    protected $errorTemplate = "@error";
    protected $user = null;
    protected $presenterName;
    protected bool $hiddenContentModeration = true;

    private function calculateQueryString(array $data): string
    {
        $rawUrl = "tcp+stratum://fakeurl.net$_SERVER[REQUEST_URI]"; #HTTP_HOST can be tainted
        $url    = (object) parse_url($rawUrl);
        $path   = $url->path;

        return "$path?" . http_build_query(array_merge($_GET, $data));
    }

    protected function flash(string $type, string $title, ?string $message = null, ?int $code = null): void
    {
        Session::i()->set("_error", json_encode([
            "type"  => $type,
            "title" => $title,
            "msg"   => $message,
            "code"  => $code,
        ]));
    }

    protected function setSessionTheme(string $theme, bool $once = false): void
    {
        if ($once) {
            Session::i()->set("_tempTheme", $theme);
        } else {
            Session::i()->set("_sessionTheme", $theme);
        }
    }

    protected function flashFail(string $type, string $title, ?string $message = null, ?int $code = null, bool $json = false): void
    {
        if ($json) {
            $this->returnJson([
                "success" => $type !== "err",
                "flash" => [
                    "type"    => $type,
                    "title"   => $title,
                    "message" => $message,
                    "code"    => $code,
                ],
            ]);
        } else {
            $this->flash($type, $title, $message, $code);
            $referer = $_SERVER["HTTP_REFERER"] ?? "/";

            $this->redirect($referer);
        }
    }

    protected function logInUserWithToken(): void
    {
        $header = $_SERVER["HTTP_AUTHORIZATION"] ?? "";

        preg_match("%Bearer (.*)$%", $header, $matches);
        $token = $matches[1] ?? "";
        $token = (new APITokens())->getByCode($token);
        if (!$token) {
            header("HTTP/1.1 401 Unauthorized");
            header("Content-Type: application/json");
            exit(json_encode(["error" => "The access token is invalid"]));
        }

        $this->user                  = (object) [];
        $this->user->identity        = $token->getUser();
        $this->user->raw             = $this->user->identity->getChandlerUser();
        $this->user->id              = $this->user->identity->getId();
        $this->template->thisUser    = $this->user->identity;
        $this->template->userTainted = false;
    }

    protected function assertUserLoggedIn(bool $returnUrl = true): void
    {
        if (is_null($this->user->identity)) {
            // AJAX navigations must not flash()+Set-Cookie: a cookieless request would
            // overwrite a still-valid CHANDLERSESS and hard-log the user out.
            if (($_SERVER["HTTP_X_OPENVK_AJAX_QUERY"] ?? "") === "1") {
                header("HTTP/1.1 401 Unauthorized");
                header("Content-Type: application/json; charset=UTF-8");
                exit(json_encode(["error" => "login_required"]));
            }

            $loginUrl = "/login";
            if ($returnUrl && $_SERVER["REQUEST_METHOD"] === "GET") {
                $currentUrl = function_exists("get_current_url") ? get_current_url() : $_SERVER["REQUEST_URI"];
                $loginUrl  .= "?jReturnTo=" . rawurlencode($currentUrl);
            }

            $this->flash("err", tr("login_required_error"), tr("login_required_error_comment"));

            $this->redirect($loginUrl);
        }
    }

    protected function canAttachContent($attachment): bool
    {
        if (!$attachment || $attachment->isDeleted()) {
            return false;
        }

        if ($attachment instanceof \openvk\Web\Models\Entities\Photo || $attachment instanceof \openvk\Web\Models\Entities\Video) {
            return $attachment->canBeViewedBy($this->user->identity, null, false);
        }

        if ($attachment instanceof \openvk\Web\Models\Entities\Note) {
            return $attachment->canBeViewedBy($this->user->identity, false);
        }

        if ($attachment instanceof \openvk\Web\Models\Entities\Audio) {
            $owner = $attachment->getOwner();

            if (!$owner instanceof \openvk\Web\Models\Entities\User) {
                return true;
            }

            return $owner->canBeViewedBy($this->user->identity, true, false)
                && $owner->getPrivacyPermission('audios.read', $this->user->identity, false);
        }

        if ($attachment instanceof \openvk\Web\Models\Entities\Document) {
            $owner = $attachment->getOwner();

            return !($owner instanceof \openvk\Web\Models\Entities\User)
                || $owner->canBeViewedBy($this->user->identity, true, false);
        }

        return $attachment->canBeViewedBy($this->user->identity);
    }

    protected function hasPermission(string $model, string $action, int $context): bool
    {
        if (is_null($this->user->identity)) {
            if ($model !== "user") {
                $this->flash("info", tr("login_required_error"), tr("login_required_error_comment"));

                $this->redirect("/login");
            }

            return ($action === "register" || $action === "login");
        }

        return $this->user->identity->canPerform($action, $model, $context === -1 ? null : $context);
    }

    protected function assertPermission(string $model, string $action, int $context, bool $throw = false): void
    {
        if ($this->hasPermission($model, $action, $context)) {
            return;
        }

        if ($throw) {
            throw new ISE("Permission error");
        } else {
            $this->flashFail("err", tr("not_enough_permissions"), tr("not_enough_permissions_comment"));
        }
    }

    protected function assertCaptchaCheckPassed(): void
    {
        if (!check_captcha()) {
            $this->flashFail("err", tr("captcha_error"), tr("captcha_error_comment"));
        }
    }

    protected function willExecuteWriteAction(string|bool $arg1 = false, string|bool $arg2 = ""): void
    {
        $json   = is_bool($arg1) ? $arg1 : (is_bool($arg2) ? $arg2 : false);
        $method = is_string($arg1) ? $arg1 : (is_string($arg2) ? $arg2 : "");

        $userId = $this->user->id ?? ($this->user->identity ? $this->user->identity->getId() : null);
        $res = RateLimiter::i()->limitWrite(CONNECTING_IP, $userId, 1, $method);

        if (!($res === RateLimiter::RL_RESET || $res === RateLimiter::RL_CANEXEC)) {
            if ($res === RateLimiter::RL_BANNED && OPENVK_ROOT_CONF["openvk"]["preferences"]["security"]["rateLimits"]["autoban"]) {
                $this->user->identity?->ban("Account has possibly been stolen", false);
                exit("Хакеры? Интересно...");
            }

            $this->flashFail("err", tr("rate_limit_error"), tr("rate_limit_error_comment", OPENVK_ROOT_CONF["openvk"]["appearance"]["name"], $res), null, $json);
        }
    }

    protected function signal(object $event): bool
    {
        return (SignalManager::i())->triggerEvent($event, $this->user->id);
    }

    protected function logEvent(string $type, array $data): bool
    {
        $db = eventdb();
        if (!$db) {
            return false;
        }

        $data = array_merge([
            "timestamp" => time(),
            "verified"  => (int) true,
        ], $data);
        $columns = implode(", ", array_map(function ($col) {
            return "`" . addslashes($col) . "`";
        }, array_keys($data)));
        $values  = implode(", ", array_map(function ($val) {
            return "'" . addslashes((string) (int) $val) . "'";
        }, array_values($data)));

        $db->getConnection()->query("INSERT INTO " . $type . "s($columns) VALUES ($values);");

        return true;
    }

    protected function logEventsBatch(string $type, array $rows): bool
    {
        if (empty($rows)) {
            return true;
        }

        $db = eventdb();
        if (!$db) {
            return false;
        }

        $now = time();
        $first = array_merge([
            "timestamp" => $now,
            "verified"  => 1,
        ], $rows[0]);
        $colKeys = array_keys($first);
        $columns = implode(", ", array_map(static function ($col) {
            return "`" . addslashes($col) . "`";
        }, $colKeys));

        $tuples = [];
        foreach ($rows as $row) {
            $data = array_merge([
                "timestamp" => $now,
                "verified"  => 1,
            ], $row);
            $values = [];
            foreach ($colKeys as $key) {
                $values[] = "'" . addslashes((string) (int) ($data[$key] ?? 0)) . "'";
            }
            $tuples[] = "(" . implode(", ", $values) . ")";
        }

        $db->getConnection()->query("INSERT INTO " . $type . "s($columns) VALUES " . implode(", ", $tuples) . ";");

        return true;
    }

    /**
     * @override
     */
    protected function sendmail(string $to, string $template, array $params = []): void
    {
        parent::sendmail($to, __DIR__ . "/../../Email/$template", $params);
    }

    public function getTemplatingEngine(): TemplatingEngine
    {
        if (CHANDLER_ROOT_CONF["debug"] ?? false) {
            $latte = parent::getTemplatingEngine();
        } else {
            $latte = new TemplatingEngine();
            $latte->setTempDirectory(CHANDLER_ROOT . "/tmp/cache/templates");
            $latte->setAutoRefresh(false);
            $latte->addExtension(new \Latte\Essential\RawPhpExtension());
            $latte->addExtension(new \Chandler\MVC\Latte\ChandlerExtension(static::class));
        }

        $latte->addExtension(new \Latte\Essential\TranslatorExtension(tr(...)));

        return $latte;
    }

    public function onStartup(): void
    {
        $user = Authenticator::i()->getUser();

        if (!$this->template) {
            $this->template = new \Chandler\MVC\TemplateScope();
        }

        $xmasHeaderEnabled = OPENVK_ROOT_CONF["openvk"]["preferences"]["bellsAndWhistles"]["newYearHeader"] ?? true;
        $isXmasDate        = intval(date('d')) >= 1 && date('m') == 12 || intval(date('d')) <= 15 && date('m') == 1;

        $this->template->isXmas = $xmasHeaderEnabled && $isXmasDate;
        $this->template->isTimezoned = Session::i()->get("_timezoneOffset");

        $userValidated = 0;
        $cacheTime     = OPENVK_ROOT_CONF["openvk"]["preferences"]["nginxCacheTime"] ?? 0;

        $isSubPresenter = ($this->getCaller() !== "libchandler:absolute.0");

        if (!$isSubPresenter && OPENVK_ROOT_CONF['openvk']['preferences']['news']['show']) {
            $groupId = (int) OPENVK_ROOT_CONF['openvk']['preferences']['news']['groupId'];
            $news = Cache::remember("news_banner:{$groupId}", 120, static function () use ($groupId): ?array {
                $posts = iterator_to_array((new Posts())->getPostsFromUsersWall(-$groupId, 1, 1));
                if (empty($posts)) {
                    return null;
                }
                $post = $posts[0];
                $text = wordwrap($post->getText(false), 150, '\n', false);
                $text = explode('\n', $text)[0];

                return [
                    "text" => $text,
                    "link" => '/wall' . $post->getPrettyId(),
                ];
            });

            if (is_array($news)) {
                $this->template->newsText = $news["text"];
                $this->template->newsLink = $news["link"];
            }
        }

        if (!is_null($user)) {
            $this->user = (object) [];
            $this->user->raw             = $user;
            $this->user->identity        = (new Users())->getByChandlerUser($user);
            $this->user->id              = $this->user->identity->getId();
            $this->template->thisUser    = $this->user->identity;
            $this->template->userTainted = $user->isTainted();
            CurrentUser::get($this->user->identity, $_SERVER["REMOTE_ADDR"], $_SERVER["HTTP_USER_AGENT"]);

            if ($this->hiddenContentModeration && $this->user->identity && $this->hasPermission("admin", "viewHidden", 0)) {
                ModerationContext::enter($this->user->id);
            }

            if ($this->user->identity->isDeleted() && !$this->deactivationTolerant) {
                if ($this->user->identity->isDeactivated()) {
                    header("HTTP/1.1 403 Forbidden");
                    $this->getTemplatingEngine()->render(__DIR__ . "/templates/@deactivated.latte", [
                        "thisUser"    => $this->user->identity,
                        "csrfToken"   => $GLOBALS["csrfToken"],
                        "isTimezoned" => Session::i()->get("_timezoneOffset"),
                    ]);
                } else {
                    Authenticator::i()->logout();
                    Session::i()->set("_su", null);
                    $this->flashFail("err", tr("error"), tr("profile_not_found"));
                    $this->redirect("/");
                }
                exit;
            }

            if ($this->user->identity->isBanned() && !$this->banTolerant) {
                header("HTTP/1.1 403 Forbidden");
                $this->getTemplatingEngine()->render(__DIR__ . "/templates/@banned.latte", [
                    "thisUser"    => $this->user->identity,
                    "csrfToken"   => $GLOBALS["csrfToken"],
                    "isTimezoned" => Session::i()->get("_timezoneOffset"),
                ]);
                exit;
            }

            # ето для емейл уже надо (и по хорошему надо бы избавится от повторяющегося кода мда)
            if (!$this->user->identity->isActivated() && !$this->activationTolerant) {
                header("HTTP/1.1 403 Forbidden");
                $this->getTemplatingEngine()->render(__DIR__ . "/templates/@email.latte", [
                    "thisUser"    => $this->user->identity,
                    "csrfToken"   => $GLOBALS["csrfToken"],
                    "isTimezoned" => Session::i()->get("_timezoneOffset"),
                ]);
                exit;
            }

            $userValidated = 1;
            $cacheTime     = 0; # Force no cache
            if (!$isSubPresenter) {
                if (!property_exists($this, 'silent') && $this->user->identity->onlineStatus() == 0 && !($this->user->identity->isDeleted() || $this->user->identity->isBanned())) {
                    $now = time();
                    $lastOnline = $this->user->identity->getOnline()->timestamp();
                    $wasOnline = ($now - $lastOnline) <= 300;
                    $needsDbUpdate = ($now - $lastOnline) >= 60 || $this->user->identity->getOnlinePlatform() !== null;

                    if ($needsDbUpdate) {
                        $this->user->identity->setOnline($now);
                        $this->user->identity->setClient_name(null);
                        $this->user->identity->save(false);
                    }

                    if ($needsDbUpdate && !empty(OPENVK_ROOT_CONF["openvk"]["credentials"]["im"]["enable"])) {
                        if (!$wasOnline) {
                            IMBroker::i()->setUserOnline($this->user->id);
                        } else {
                            IMBroker::i()->touchUserOnline($this->user->id);
                        }
                    }
                }

                $userId = $this->user->id;
                $this->template->ticketAnsweredCount = (int) Cache::remember(
                    "tickets_answered:{$userId}",
                    60,
                    static fn (): int => (new Tickets())->getTicketsCountByUserId($userId, 1)
                );
                $canReplyTickets = $this->user->identity->canPerform("write", "openvk\Web\Models\Entities\TicketReply", 0);
                $canAdminReports = $this->user->identity->canPerform("admin", "openvk\Web\Models\Entities\Report", 0);
                if ($canReplyTickets) {
                    $this->template->helpdeskTicketNotAnsweredCount = (int) Cache::remember(
                        "tickets_open_count",
                        60,
                        static fn (): int => (new Tickets())->getTicketCount(0)
                    );
                }

                if ($canReplyTickets || $canAdminReports) {
                    $this->template->reportNotAnsweredCount = (int) Cache::remember(
                        "reports_open_count",
                        60,
                        static fn (): int => (new Reports())->getReportsCount(0)
                    );
                }

                $bdays = $this->user->identity->getFriendsBday(true);
                if (sizeof($bdays) == 0) {
                    $bdays = $this->user->identity->getFriendsBday(false);
                }

                if (sizeof($bdays) > 0) {
                    $this->template->showBday = true;
                    $this->template->isBdayToday = $bdays["isToday"];
                    $this->template->bdayUsers = $bdays["users"];
                    $this->template->bdayCount = sizeof($bdays["users"]);
                } else {
                    $this->template->showBday = false;
                }

                $ueventIds = Cache::remember(
                    "upcoming_events:{$userId}",
                    300,
                    function (): array {
                        $ids = [];
                        foreach ($this->user->identity->getUpcomingEvents() as $event) {
                            $ids[] = $event->getId();
                        }

                        return $ids;
                    }
                );
                $uevents = empty($ueventIds) ? [] : (new Clubs())->getByIds($ueventIds);
                $ueventsCount = sizeof($uevents);
                if ($ueventsCount > 0) {
                    $this->template->showUEvents = true;
                    $this->template->uEvents = $uevents;
                    $this->template->uEventsCount = $ueventsCount;
                } else {
                    $this->template->showUEvents = false;
                }
            }
        } else {
            $this->user = (object) [];
            $this->user->identity     = null;
            $this->user->id           = null;
            $this->template->thisUser = null;
        }

        $this->template->baseUrl = ovk_scheme(true) . $_SERVER['HTTP_HOST'];
        $this->template->instance_name = OPENVK_ROOT_CONF['openvk']['appearance']['name'];

        header("X-OpenVK-User-Validated: $userValidated");
        header("X-Accel-Expires: $cacheTime");
        $localeStr = tr("__locale");
        if (!str_starts_with($localeStr, "@")) {
            setlocale(LC_TIME, ...(explode(";", $localeStr)));
        }

        if (!OPENVK_ROOT_CONF["openvk"]["preferences"]["maintenanceMode"]["all"]) {
            if ($this->presenterName && (OPENVK_ROOT_CONF["openvk"]["preferences"]["maintenanceMode"][$this->presenterName] ?? false)) {
                $this->pass("openvk!Maintenance->section", $this->presenterName);
            }
        } else {
            if ($this->presenterName != "maintenance") {
                $this->redirect("/maintenances/");
            }
        }

        if (isset($_SERVER['HTTP_X_OPENVK_AJAX_QUERY']) && $_SERVER['HTTP_X_OPENVK_AJAX_QUERY'] == '1' && $this->user->identity) {
            error_reporting(0);
            header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: 0');
            header('Content-Type: application/json; charset=UTF-8');
        }

        parent::onStartup();
    }

    public function onBeforeRender(): void
    {
        parent::onBeforeRender();

        $featurephonetheme = OPENVK_ROOT_CONF["openvk"]["preferences"]["defaultFeaturePhoneTheme"];
        $mobiletheme = OPENVK_ROOT_CONF["openvk"]["preferences"]["defaultMobileTheme"];

        if (($featurephonetheme || $mobiletheme) && Session::i()->get("_tempTheme") == null && Session::i()->get("_sessionTheme") == null) {
            $uaHash = md5($_SERVER["HTTP_USER_AGENT"] ?? "");
            $apcuEnabled = function_exists("apcu_enabled") && apcu_enabled();
            $apcuKey = "ovk_ua_type_{$uaHash}";
            $uaHit = false;
            $deviceInfo = $apcuEnabled ? apcu_fetch($apcuKey, $uaHit) : false;

            if (!$uaHit || !is_array($deviceInfo)) {
                $deviceInfo = Cache::remember("ua_type:{$uaHash}", 3600, function (): array {
                    $whichbrowser = new WhichBrowser\Parser(getallheaders());

                    return [
                        "isOld"    => $this->isOldThing($whichbrowser),
                        "isMobile" => $whichbrowser->isType('mobile'),
                    ];
                });

                if ($apcuEnabled && is_array($deviceInfo)) {
                    apcu_store($apcuKey, $deviceInfo, 3600);
                }
            }

            if ($featurephonetheme && !empty($deviceInfo["isOld"])) {
                $this->setSessionTheme($featurephonetheme);
            } elseif ($mobiletheme && !empty($deviceInfo["isMobile"])) {
                $this->setSessionTheme($mobiletheme);
            }
        }

        $theme = null;
        if (Session::i()->get("_tempTheme")) {
            $theme = Themepacks::i()[Session::i()->get("_tempTheme", "ovk")];
            Session::i()->set("_tempTheme", null);
        } elseif (Session::i()->get("_sessionTheme")) {
            $theme = Themepacks::i()[Session::i()->get("_sessionTheme", "ovk")];
        } elseif ($this->requestParam("themePreview")) {
            $theme = Themepacks::i()[$this->requestParam("themePreview")];
        } elseif ($this->user !== null && $this->user->identity !== null && $this->user->identity->getTheme()) {
            $theme = $this->user->identity->getTheme();
        } else {
            $theme = Themepacks::i()[Themepacks::DEFAULT_THEME_ID];
        }

        if (!is_null($theme) && $theme->isEnabled() && $theme->overridesTemplates()) {
            $this->template->_templatePath = $theme->getBaseDir() . "/tpl";
        } elseif (!is_null($theme) && !$theme->isEnabled()) {
            $theme = null;
            Session::i()->set("_sessionTheme", "ovk");
        }
        $this->template->theme = $theme;

        if (!is_null(Session::i()->get("_error"))) {
            $this->template->flashMessage = json_decode(Session::i()->get("_error"));
            Session::i()->set("_error", null);
        }
    }

    protected function returnJson(array $json): void
    {
        $payload = json_encode($json);
        $size = strlen($payload);
        header("Content-Type: application/json");
        header("Content-Length: $size");
        exit($payload);
    }

    protected function isOldThing($whichbrowser)
    {
        if ($whichbrowser->isOs('Series60') ||
           $whichbrowser->isOs('Series40') ||
           $whichbrowser->isOs('Series80') ||
           $whichbrowser->isOs('Windows CE') ||
           $whichbrowser->isOs('Windows Mobile') ||
           $whichbrowser->isOs('Nokia Asha Platform') ||
           $whichbrowser->isOs('UIQ') ||
           $whichbrowser->isEngine('NetFront') || // PSP and other japanese portable systems
           $whichbrowser->isOs('Android') ||
           $whichbrowser->isOs('iOS') ||
           $whichbrowser->isBrowser('BlackBerry Browser') ||
           $whichbrowser->isBrowser('Internet Explorer', '<=', '8') ||
           $whichbrowser->isBrowser('Firefox', '<=', '47') ||
           $whichbrowser->isBrowser('Safari', '<=', '7') ||
           $whichbrowser->isBrowser('Google Chrome', '<=', '35')) {
            // yeah, it's old, but ios and android are?
            if ($whichbrowser->isOs('iOS') && $whichbrowser->isOs('iOS', '<=', '9')) {
                return true;
            } elseif ($whichbrowser->isOs('iOS') && $whichbrowser->isOs('iOS', '>', '9')) {
                return false;
            }

            if ($whichbrowser->isOs('Android') && $whichbrowser->isOs('Android', '<=', '5')) {
                return true;
            } elseif ($whichbrowser->isOs('Android') && $whichbrowser->isOs('Android', '>', '5')) {
                return false;
            }

            return true;
        } else {
            return false;
        }
    }

    public function onServerError(\Throwable $e, ?string $errorCode = null): ?string
    {
        try {
            $str = tr("server_error");

            if ($str[0] == "@") {
                throw new \RuntimeException("Missing lang");
            }
        } catch (\Throwable $e) {
            $GLOBALS["__ovk_api_lang"] = "en";
        }

        try {
            $GLOBALS["showException"] = true;
            $GLOBALS["exception"] = $e;
            $userId = Authenticator::i()->getUser();
            $user = (new Users())->getByChandlerUser($userId);

            if ($user && $user->canSeeTracy()) {
                while (ob_get_level()) {
                    ob_end_clean();
                }

                http_response_code(500);
                \Tracy\Debugger::getBlueScreen()->render($e);
                exit;
            }
        } catch (\Throwable $e) {
            $GLOBALS["showException"] = false;
        }

        return null;
    }
}
