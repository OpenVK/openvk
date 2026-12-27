<?php

declare(strict_types=1);

namespace openvk\Web\Presenters;

use Chandler\Security\Authenticator;
use Chandler\Database\DatabaseConnection as DB;
use openvk\VKAPI\Exceptions\APIErrorException;
use openvk\Web\Models\Entities\{User, APIToken};
use openvk\Web\Models\Repositories\{Users, APITokens};
use lfkeitel\phptotp\{Base32, Totp};
use WhichBrowser;
use MessagePack\Packer;

final class VKAPIPresenter extends OpenVKPresenter
{
    protected $silent = true;
    protected bool $hiddenContentModeration = false;
    private ?string $currentObject = null;
    private ?string $currentMethod = null;

    private function logRequest(string $object, string $method): void
    {
        $date   = date(DATE_COOKIE);
        $params = json_encode($_REQUEST);
        $log    = "[$date] $object.$method called with $params\r\n";
        file_put_contents(OPENVK_ROOT . "/VKAPI/debug.log", $log, FILE_APPEND | LOCK_EX);
    }

    private function fail(int $code, string $message, string $object, string $method): void
    {
        $this->processVKAPIVersion();

        $methodName = (!empty($object) && !empty($method)) ? "$object.$method" : ($object ?: $method);
        $payload = [
            "error_code"     => $code,
            "error_msg"      => $message,
            "request_params" => [
                [
                    "key"   => "method",
                    "value" => $methodName,
                ],
                [
                    "key"   => "oauth",
                    "value" => 1,
                ],
            ],
        ];

        foreach ($_GET as $key => $value) {
            array_unshift($payload["request_params"], [ "key" => $key, "value" => $value ]);
        }

        if (\VKAPI_DECL_VER !== \VKAPI_OVK_APP) {
            $payload = [
                "error" => $payload,
            ];
        }

        $callback = $this->queryParam("callback");
        if (\VKAPI_DECL_VER !== \VKAPI_OVK_APP) {
            // don't exactly know why it throws 200 if there's definately an error
            header("HTTP/1.1 200 OK");
        } else {
            header("HTTP/1.1 400 Bad API Call");
        }
        $this->packMessage($payload, $callback);
    }

    private function twofaFail(int $userId, string $data): void
    {
        header("HTTP/1.1 401 Unauthorized");
        header("Content-Type: application/json");

        $payload = [
            "error"             => "need_validation",
            "error_description" => "use app code",
            "validation_type"   => "2fa_app",
            "validation_sid"    => "2fa_" . $userId . "_2839041_randommessdontread",
            "phone_mask"        => "+374 ** *** 420",
            "redirect_uri"      => ovk_scheme(true) . $_SERVER["HTTP_HOST"] . "/2fa?data=" . base64_encode($data),
            "validation_resend" => "nowhere",
        ];

        $this->packMessage($payload);
    }

    private function badMethod(string $object, string $method): void
    {
        $this->fail(3, "Unknown method passed.", $object, $method);
    }

    private function badMethodCall(string $object, string $method, string $param): void
    {
        $this->fail(100, "Required parameter '$param' missing.", $object, $method);
    }

    public function onServerError(\Throwable $e, ?string $errorCode = null): ?string
    {
        error_log("VKAPI onServerError: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n" . $e->getTraceAsString());

        if (defined("CHANDLER_ROOT_CONF") && (CHANDLER_ROOT_CONF["debug"] ?? false)) {
            return null;
        }

        $object = $this->currentObject ?? "";
        $method = $this->currentMethod ?? "";

        if (empty($object) && empty($method)) {
            $uri = parse_url($_SERVER["REQUEST_URI"] ?? "", PHP_URL_PATH) ?? "";
            if (preg_match('#/method/([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)#', $uri, $m)) {
                $object = $m[1];
                $method = $m[2];
            } elseif (!empty($_REQUEST["method"])) {
                $reqMethod = (string) $_REQUEST["method"];
                if (str_contains($reqMethod, ".")) {
                    [$object, $method] = explode(".", $reqMethod, 2);
                } else {
                    $object = $reqMethod;
                    $method = "";
                }
            }
        }

        $code    = 10;
        $message = "Internal server error: could not process request";

        try {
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
        } catch (\Throwable $ex) {

        }

        $this->fail($code, $message, $object ?: "server", $method ?: "error");

        return null;
    }

    public function onStartup(): void
    {
        parent::onStartup();
        $this->setupApiLanguage();

        # idk, but in case we will ever support non-standard HTTP credential authflow
        $origin = "*";
        if (isset($_SERVER["HTTP_REFERER"])) {
            $refOrigin = parse_url($_SERVER["HTTP_REFERER"], PHP_URL_SCHEME) . "://" . parse_url($_SERVER["HTTP_REFERER"], PHP_URL_HOST);
            if ($refOrigin !== false) {
                $origin = $refOrigin;
            }
        }

        if (!is_null($this->queryParam("requestPort"))) {
            $origin .= ":" . ((int) $this->queryParam("requestPort"));
        }

        header("Access-Control-Allow-Origin: $origin");

        if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
            header("Access-Control-Allow-Methods: POST, PUT, DELETE");
            header("Access-Control-Allow-Headers: " . $_SERVER["HTTP_ACCESS_CONTROL_REQUEST_HEADERS"]);
            header("Access-Control-Max-Age: -1");
            exit; # Terminate request processing as this is definitely a CORS preflight request.
        }
    }

    public function renderPhotoUpload(string $signature): void
    {
        $secret            = CHANDLER_ROOT_CONF["security"]["secret"];
        $queryString       = explode("&", rawurldecode($_SERVER["QUERY_STRING"]))[0];
        $computedSignature = hash_hmac("sha3-224", $queryString, $secret);
        if (!(strlen($signature) == 56 && sodium_memcmp($signature, $computedSignature) == 0)) {
            header("HTTP/1.1 422 Unprocessable Entity");
            exit("Try harder <3");
        }

        $data = unpack("vDOMAIN/Z10FIELD/vMF/vMP/PTIME/PUSER/PGROUP", base64_decode($queryString));
        if ((time() - $data["TIME"]) > 600) {
            header("HTTP/1.1 422 Unprocessable Entity");
            exit("Expired");
        }

        $folder   = __DIR__ . "/../../tmp/api-storage/photos";
        $maxSize  = OPENVK_ROOT_CONF["openvk"]["preferences"]["uploads"]["api"]["maxFileSize"];
        $maxFiles = OPENVK_ROOT_CONF["openvk"]["preferences"]["uploads"]["api"]["maxFilesPerDomain"];

        $usrFiles = sizeof(glob("$folder/$data[USER]_*.oct"));
        if ($usrFiles >= $maxFiles) {
            $usrFiles = $this->evictOldestPendingUploads($folder, (string) $data["USER"], $maxFiles);

            if ($usrFiles >= $maxFiles) {
                $pendingInfo = $this->getPendingUploadInfo($folder, $data["USER"]);

                header("HTTP/1.1 507 Insufficient Storage");
                $this->packMessage([
                    "error" => "insufficient_storage",
                    "error_description" => "There are $maxFiles pending already. Please save them before uploading more :3",
                    "pending_uploads" => $pendingInfo,
                ]);
            }
        }

        # Not multifile
        if ($data["MF"] === 0) {
            $file = $_FILES[$data["FIELD"]];

            if (!$file) {
                header("HTTP/1.0 400");
                exit("No file");
            } elseif ($file["error"] != UPLOAD_ERR_OK) {
                header("HTTP/1.0 500");
                exit("File could not be consumed");
            } elseif ($file["size"] > $maxSize) {
                header("HTTP/1.0 507 Insufficient Storage");
                exit("File is too big");
            }

            $slot = $this->getNextUploadSlot($folder, (string) $data["USER"]);
            if (!move_uploaded_file($file["tmp_name"], "$folder/$data[USER]_$slot.oct")) {
                header("HTTP/1.0 500");
                exit("File could not be saved");
            }
            header("HTTP/1.0 202 Accepted");

            $photo = $data["USER"] . "|" . $slot . "|" . $data["GROUP"];
            $this->packMessage([
                "server" => (int) ($data["TIME"] ?? 1),
                "photo"  => $photo,
                "hash"   => hash_hmac("sha3-224", $photo, $secret),
            ]);
        }

        $files = [];
        $slot  = $this->getNextUploadSlot($folder, (string) $data["USER"]);
        for ($i = 1; $i <= 5; $i++) {
            $file = $_FILES[$data["FIELD"] . $i] ?? null;
            if (!$file || $file["error"] != UPLOAD_ERR_OK || $file["size"] > $maxSize) {
                continue;
            } elseif ((sizeof($files) + $usrFiles) >= $maxFiles) {
                $usrFiles = $this->evictOldestPendingUploads($folder, (string) $data["USER"], $maxFiles, array_keys($files));

                if ((sizeof($files) + $usrFiles) >= $maxFiles) {
                    foreach ($files as $id => $f) {
                        @unlink("$folder/$data[USER]_$id.oct");
                    }

                    $pendingInfo = $this->getPendingUploadInfo($folder, $data["USER"]);

                    header("HTTP/1.1 507 Insufficient Storage");
                    header("Content-Type: application/json");
                    $this->packMessage([
                        "error" => "insufficient_storage",
                        "error_description" => "There are $maxFiles pending already. Please save them before uploading more :3",
                        "pending_uploads" => $pendingInfo,
                    ]);
                }
            }

            if (move_uploaded_file($file["tmp_name"], "$folder/$data[USER]_$slot.oct")) {
                $files[$slot] = true;
                $slot++;
            }
        }

        if (sizeof($files) === 0) {
            header("HTTP/1.0 400");
            exit("No file");
        }

        $filesManifest = [];
        foreach ($files as $id => $file) {
            $filesManifest[] = ["keyholder" => $data["USER"], "resource" => $id, "club" => $data["GROUP"]];
        }

        $filesManifest = json_encode($filesManifest);
        $manifestHash  = hash_hmac("sha3-224", $filesManifest, $secret);
        header("HTTP/1.0 202 Accepted");
        $this->packMessage([
            "server"      => "ephemeral",
            "photos_list" => $filesManifest,
            "album_id"    => "undefined",
            "hash"        => $manifestHash,
        ]);
    }

    private function evictOldestPendingUploads(string $folder, string $userId, int $maxFiles, array $protectedSlots = []): int
    {
        $files = [];

        foreach (glob("$folder/{$userId}_*.oct") as $file) {
            if (!preg_match("/_(\\d+)\\.oct$/", basename($file), $matches)) {
                continue;
            }

            $slot = (int) $matches[1];
            if (in_array($slot, $protectedSlots, true)) {
                continue;
            }

            $mtime = @filemtime($file);
            $files[] = ["path" => $file, "mtime" => $mtime === false ? 0 : $mtime];
        }

        usort($files, fn($a, $b) => $a["mtime"] <=> $b["mtime"]);

        $count = sizeof($files) + sizeof($protectedSlots);

        foreach ($files as $file) {
            if ($count < $maxFiles) {
                break;
            }

            if (@unlink($file["path"])) {
                $count--;
            }
        }

        return $count;
    }

    private function getNextUploadSlot(string $folder, string $userId): int
    {
        $slot = 0;

        foreach (glob("$folder/{$userId}_*.oct") as $file) {
            if (preg_match("/_(\\d+)\\.oct$/", basename($file), $matches)) {
                $slot = max($slot, (int) $matches[1]);
            }
        }

        return $slot + 1;
    }

    private function getPendingUploadInfo(string $folder, string $userId): array
    {
        $pendingFiles = glob("$folder/$userId" . "_*.oct");
        $pendingInfo = [];

        foreach ($pendingFiles as $file) {
            $filename = basename($file);
            $uploadId = str_replace([$userId . "_", ".oct"], "", $filename);
            $fileTime = filemtime($file);
            $fileSize = filesize($file);
            $ageHours = round((time() - $fileTime) / 3600, 1);

            $pendingInfo[] = [
                "upload_id" => $uploadId,
                "filename" => $filename,
                "size" => $fileSize,
                "age_hours" => $ageHours,
                "uploaded_at" => date("Y-m-d H:i:s", $fileTime),
            ];
        }

        return $pendingInfo;
    }

    private function normalizeRoamingOrigin(?string $url): ?string
    {
        if ($url === null || $url === "") {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts["scheme"]) || empty($parts["host"])) {
            return null;
        }

        if (isset($parts["user"]) || isset($parts["pass"])) {
            return null;
        }

        $scheme = strtolower($parts["scheme"]);
        if ($scheme !== "http" && $scheme !== "https") {
            return null;
        }

        $host = strtolower($parts["host"]);
        $port = $parts["port"] ?? null;
        if (($scheme === "https" && $port === 443) || ($scheme === "http" && $port === 80)) {
            $port = null;
        }

        return $scheme . "://" . $host . ($port !== null ? ":" . $port : "");
    }

    private function currentRoamingOrigin(): ?string
    {
        $host = $_SERVER["HTTP_HOST"] ?? $_SERVER["SERVER_NAME"] ?? null;
        if (!is_string($host) || $host === "") {
            return null;
        }

        return $this->normalizeRoamingOrigin(ovk_scheme(true) . $host);
    }

    private function isValidRoamingCsrfToken(): bool
    {
        $hash = $_SERVER["HTTP_X_CSRF_TOKEN"] ?? $_GET["_csrf"] ?? $_POST["_csrf"] ?? $_GET["hash"] ?? $_POST["hash"] ?? null;
        if (!is_string($hash) || $hash === "") {
            return false;
        }

        $parts = explode("#", $hash);
        if (sizeof($parts) !== 2 || $parts[0] === "" || $parts[1] === "") {
            return false;
        }

        [$mac, $nonceHex] = $parts;
        if (strlen($nonceHex) % 2 !== 0 || preg_match('/^[0-9a-fA-F]+$/', $nonceHex) !== 1) {
            return false;
        }

        $nonce = hex2bin($nonceHex);
        if ($nonce === false) {
            return false;
        }

        $router = \Chandler\MVC\Routing\Router::i();
        $route  = $router->getCurrentRoute();
        if (!$route) {
            return false;
        }

        return hash_equals($router->makeCSRFToken($route, $nonce), $hash);
    }

    private function assertRoamingRequestAllowed(string $object, string $method): void
    {
        if (!$this->isValidRoamingCsrfToken()) {
            $this->fail(-1, "User authorization failed: roaming mechanism requires a valid CSRF token.", $object, $method);
        }

        $expectedOrigin = $this->currentRoamingOrigin();
        if ($expectedOrigin === null) {
            $this->fail(-1, "User authorization failed: roaming mechanism is not allowed when redirected from other website.", $object, $method);
        }

        $secFetchSite = $_SERVER["HTTP_SEC_FETCH_SITE"] ?? null;
        if (is_string($secFetchSite) && $secFetchSite !== "") {
            if (!in_array(strtolower($secFetchSite), ["same-origin", "none"], true)) {
                $this->fail(-1, "User authorization failed: roaming mechanism is not allowed when redirected from other website.", $object, $method);
            }
        }

        $origin = $_SERVER["HTTP_ORIGIN"] ?? null;
        if (is_string($origin) && $origin !== "") {
            $origin = $this->normalizeRoamingOrigin($origin);
            if ($origin === null || !hash_equals($expectedOrigin, $origin)) {
                $this->fail(-1, "User authorization failed: roaming mechanism is not allowed when redirected from other website.", $object, $method);
            }
        }

        $referer = $_SERVER["HTTP_REFERER"] ?? null;
        if (is_string($referer) && $referer !== "") {
            $refererOrigin = $this->normalizeRoamingOrigin($referer);
            $refererPath   = parse_url($referer, PHP_URL_PATH);
            if (
                $refererOrigin === null ||
                !hash_equals($expectedOrigin, $refererOrigin) ||
                (is_string($refererPath) && str_starts_with($refererPath, "/away.php"))
            ) {
                $this->fail(-1, "User authorization failed: roaming mechanism is not allowed when redirected from other website.", $object, $method);
            }
        }
    }

    /**
     * Resolves the calling identity (and client platform) from the request, exactly as the
     * normal API entrypoint does. On authorization problems it emits an error and exits.
     *
     * @return array{0: ?User, 1: ?string, 2: ?int, 3: ?APIToken} [identity, platform, clientId, tokenObj]
     */
    private function resolveIdentity(string $object, string $method, ?string $explicitToken = null): array
    {
        $identity = null;
        $platform = null;
        $clientId = null;
        $tokenObj = null;
        $authMechanism = $this->queryParam("auth_mechanism") ?? "token";
        if ($authMechanism === "roaming") {
            if ($this->queryParam("callback")) {
                $this->fail(-1, "User authorization failed: roaming mechanism is unavailable with jsonp.", $object, $method);
            }

            if (!$this->user->identity) {
                $this->fail(5, "User authorization failed: roaming mechanism is selected, but user is not logged in.", $object, $method);
            }

            $this->assertRoamingRequestAllowed($object, $method);

            $identity = $this->user->identity;
        } else {
            $tokenStr = $explicitToken ?? $this->requestParam("access_token") ?? $this->requestParam("sid");
            if (!is_null($tokenStr)) {
                $tokenObj = (new APITokens())->getByCode($tokenStr);
            } else {
                $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
                if (empty($authHeader) && function_exists('getallheaders')) {
                    $headers = getallheaders();
                    $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? null;
                }
                if (!empty($authHeader)) {
                    $tokenStr = str_replace('Bearer ', '', $authHeader);
                    $tokenObj = (new APITokens())->getByCode($tokenStr);
                }
            }

            if ($tokenObj) {
                $identity = $tokenObj->getUser();
                $platform = $tokenObj->getPlatform();
                $clientId = $tokenObj->getClientId();

                if (empty($clientId) && !empty($platform)) {
                    $c = \openvk\VKAPI\ClientRegistry::resolve($platform);
                    if ($c && !empty($c['id'])) {
                        $clientId = $c['id'];
                    }
                }
            }

            $rawClientId = $this->requestParam("api_id") ?? $this->requestParam("client_id");
            if (!empty($rawClientId) && is_numeric($rawClientId)) {
                $clientId ??= (int) $rawClientId;
                if (empty($platform)) {
                    $c = \openvk\VKAPI\ClientRegistry::resolve($clientId);
                    if ($c && !empty($c['tag'])) {
                        $platform = $c['tag'];
                    }
                }
            }
        }

        if (!is_null($identity) && ($identity->isBanned() || $identity->isDeleted())) {
            $this->fail(18, "User was deleted or banned", $object, $method);
        }

        if (!is_null($identity) && !$identity->isActivated() && OPENVK_ROOT_CONF['openvk']['preferences']['security']['requireEmail'] === true) {
            $this->fail(7, "Access denied", $object, $method);
        }

        return [$identity, $platform, $clientId, $tokenObj];
    }

    /**
     * Instantiates the handler for $object, binds $params (name => value) to the target
     * method's signature and invokes it, returning the raw result. Reused by both the normal
     * API entrypoint and the `execute` method. Errors are thrown as APIErrorException
     * (unknown method => 3, missing required param => 100) rather than emitted directly.
     *
     * @param array<string, mixed> $params
     */
    private function callAPIMethod(string $object, string $method, array $params, $identity, $platform, ?bool &$hasRss = null, mixed $clientId = null)
    {
        $this->setupApiLanguage($params);

        $legacyAliases = [
            'getprofiles'               => ['Users', 'get'],
            'getuserinfo'               => ['Users', 'get'],
            'getviewerid'               => ['Account', 'getViewerId'],
            'getservertime'             => ['Utils', 'getServerTime'],
            'getcounters'               => ['Account', 'getCounters'],
            'getgroups'                 => ['Groups', 'get'],
            'getgroupsfull'             => ['Groups', 'get'],
            'getfriends'                => ['Friends', 'get'],
            'getphotos'                 => ['Photos', 'get'],
            'getaudios'                 => ['Audio', 'get'],
            'getaudio'                  => ['Audio', 'get'],
            'getmessages'               => ['Messages', 'get'],
            'getwall'                   => ['Wall', 'get'],
            'getstatus'                 => ['Status', 'get'],
            'setstatus'                 => ['Status', 'set'],
            'getusersettings'           => ['Account', 'getAppPermissions'],
            'getapppermissions'         => ['Account', 'getAppPermissions'],
            'getvariable'               => ['Storage', 'get'],
            'setvariable'               => ['Storage', 'set'],
            'isgroupmember'             => ['Groups', 'isMember'],
            'getcities'                 => ['Places', 'getCityById'],
            'getcountries'              => ['Places', 'getCountryById'],
            'database.getcitiesbyid'    => ['Places', 'getCityById'],
            'database.getcountriesbyid' => ['Places', 'getCountryById'],
            'database.getcities'        => ['Places', 'getCityById'],
            'database.getcountries'     => ['Places', 'getCountryById'],
        ];

        $fullMethodKey = strtolower(!empty($object) ? "$object.$method" : $method);
        if (isset($legacyAliases[$fullMethodKey])) {
            [$object, $method] = $legacyAliases[$fullMethodKey];
            if ($fullMethodKey === 'getgroupsfull') {
                $params['extended'] = 1;
            }
        } elseif (empty($object) && isset($legacyAliases[strtolower($method)])) {
            $aliasKey = strtolower($method);
            [$object, $method] = $legacyAliases[$aliasKey];
            if ($aliasKey === 'getgroupsfull') {
                $params['extended'] = 1;
            }
        }

        $object = ucfirst(strtolower($object));
        if ($object === "Execute") {
            $funcV    = $params['func_v'] ?? null;
            $clientP  = $params['client_name'] ?? $platform;
            $clientI  = $params['client_id'] ?? $clientId;
            $procPath = $this->resolveProcedurePath($method, $clientP, $clientI, $funcV);
            if (!$procPath) {
                throw new APIErrorException("Unknown method passed.", 3);
            }

            $code   = file_get_contents($procPath);
            $tokens = (new \openvk\VKAPI\VKScript\Lexer($code))->tokenize();
            $ast    = (new \openvk\VKAPI\VKScript\Parser($tokens))->parse();

            $subInterpreter = new \openvk\VKAPI\VKScript\Interpreter(
                function (string $subObj, string $subMethod, array $subParams) use ($identity, $platform, $clientId) {
                    $hasRss = false;
                    return $this->callAPIMethod($subObj, $subMethod, $subParams, $identity, $platform, $hasRss, $clientId);
                },
                $params
            );

            return $subInterpreter->run($ast);
        }

        $handlerClass = "openvk\\VKAPI\\Handlers\\$object";
        if (!class_exists($handlerClass)) {
            throw new APIErrorException("Unknown method passed.", 3);
        }

        $handler = new $handlerClass($identity, $platform);
        if (!is_callable([$handler, $method])) {
            throw new APIErrorException("Unknown method passed.", 3);
        }

        // Way to bypass restrictions in App Stores. Check code comment for isMusicAvailable func
        if (!is_null($identity) && !$this->isMusicAvailable($identity->getId()) && $object == "Audio") {
            throw new APIErrorException("Unknown method passed.", 3);
        }

        $hasRss = false;
        $route  = new \ReflectionMethod($handler, $method);
        $args   = [];
        $paramAliases = [
            'user_ids'    => ['uids', 'uid', 'user_id', 'member_ids'],
            'user_id'     => ['uid', 'member_id'],
            'member_id'   => ['user_id', 'uid'],
            'group_ids'   => ['gids', 'gid', 'group_id'],
            'group_id'    => ['gid'],
            'owner_id'    => ['oid'],
            'message_ids' => ['mids', 'mid', 'message_id'],
            'message_id'  => ['mid'],
            'chat_id'     => ['cid'],
            'album_id'    => ['aid'],
            'photo_id'    => ['pid'],
            'video_id'    => ['vid'],
            'audio_id'    => ['aid'],
            'topic_id'    => ['tid'],
            'comment_id'  => ['cid'],
            'post_id'     => ['pid'],
            'posts'       => ['post_ids', 'pids'],
            'audios'      => ['audio_ids', 'aids'],
            'photos'      => ['photo_ids', 'pids'],
            'videos'      => ['video_ids', 'vids'],
            'docs'        => ['doc_ids', 'dids'],
            'cids'        => ['city_ids', 'country_ids', 'cid', 'city_id', 'country_id'],
            'city_ids'    => ['cids', 'cid', 'city_id'],
            'country_ids' => ['cids', 'cid', 'country_id'],
            'message'     => ['msg', 'text'],
            'text'        => ['message', 'msg'],
            'start_from'  => ['from'],
            'from'        => ['start_from'],
            'sticker_id'  => ['sticker', 'stk_id'],
            'product_id'  => ['stickerpack_id', 'pack_id'],
            'product_ids' => ['product_id', 'stickerpack_ids', 'pack_ids'],
        ];

        $declaredParamNames = array_map(fn($p) => $p->getName(), $route->getParameters());
        $consumedParams = [];

        foreach ($route->getParameters() as $parameter) {
            $paramName = $parameter->getName();
            if ($paramName == 'rss') {
                $hasRss = true;
            }

            $val = $params[$paramName] ?? null;
            if (!is_null($val)) {
                $consumedParams[$paramName] = true;
            } elseif (isset($paramAliases[$paramName])) {
                foreach ($paramAliases[$paramName] as $alias) {
                    if (isset($params[$alias])) {
                        if (in_array($alias, $declaredParamNames, true) || isset($consumedParams[$alias])) {
                            continue;
                        }
                        $val = $params[$alias];
                        $consumedParams[$alias] = true;
                        break;
                    }
                }
            }

            if (is_null($val)) {
                if ($parameter->allowsNull()) {
                    $val = null;
                } elseif ($parameter->isDefaultValueAvailable()) {
                    $val = $parameter->getDefaultValue();
                } elseif ($parameter->isOptional()) {
                    $val = null;
                } else {
                    throw new APIErrorException("Required parameter '" . $parameter->getName() . "' missing.", 100);
                }
            }

            try {
                // Проверка типа параметра
                $type = $parameter->getType();
                if (!$type || !$type->isBuiltin() || is_null($val) || $type->getName() === "mixed") {
                    $args[] = $val;
                } else {
                    if (is_array($val) && $type->getName() === "string") {
                        $flat = [];
                        array_walk_recursive($val, function ($v) use (&$flat) {
                            if (!is_null($v) && $v !== '') {
                                $flat[] = $v;
                            }
                        });
                        $val = implode(',', array_unique($flat));
                    } else {
                        settype($val, $type->getName());
                    }
                    $args[] = $val;
                }
            } catch (\Throwable $e) {
                // Just ignore the exception, since
                // some args are intended for internal use
            }
        }

        $this->processVKAPIVersion();

        return $handler->{$method}(...$args);
    }

    public function processVKAPIVersion(string $default = "5.9999"): void
    {
        if (defined("VKAPI_DECL_VER")) {
            return;
        }

        $version = (string) ($this->requestParam("v") ?? $default);
        $parts = explode('.', $version);

        define("VKAPI_DECL_VER", $version);
        define("VKAPI_OVK_APP", "5.9999");
        define("VKAPI_DECL_VER_MAJOR", (int) ($parts[0] ?? 5));
        define("VKAPI_DECL_VER_MINOR", (int) ($parts[1] ?? 0));
    }

    public function setupApiLanguage(mixed $langParam = null): void
    {
        $rawLang = null;
        if (is_array($langParam)) {
            $rawLang = $langParam["lang"] ?? null;
        } elseif (is_string($langParam) || is_numeric($langParam)) {
            $rawLang = $langParam;
        }

        if ($rawLang === null || $rawLang === "") {
            $rawLang = $this->requestParam("lang") ?? ($_REQUEST["lang"] ?? null);
        }

        if ($rawLang === null || $rawLang === "") {
            return;
        }

        $vkLangMap = [
            0 => "ru",
            1 => "uk",
            2 => "by",
            3 => "en",
            4 => "es",
            5 => "fi",
            6 => "de",
            7 => "it",
        ];

        if (is_numeric($rawLang) && isset($vkLangMap[(int) $rawLang])) {
            $targetLang = $vkLangMap[(int) $rawLang];
        } else {
            $rawLangStr = strtolower(trim((string) $rawLang));
            $aliases = [
                "ua"        => "uk",
                "be"        => "by",
                "kz"        => "kk",
                "zh"        => "zh-Hans",
                "zh-cn"     => "zh-Hans",
                "zh_cn"     => "zh-Hans",
                "by-lat"    => "by_lat",
                "by-latn"   => "by_lat",
                "by_latn"   => "by_lat",
                "kk-lat"    => "kk_lat",
                "kk-latn"   => "kk_lat",
                "kk_latn"   => "kk_lat",
                "sr"        => "sr_cyr",
                "sr-cyr"    => "sr_cyr",
                "sr-lat"    => "sr_lat",
                "sr-latn"   => "sr_lat",
                "sr_latn"   => "sr_lat",
                "ru-old"    => "ru_old",
                "ru-sov"    => "ru_sov",
                "ru-lat"    => "ru_lat",
            ];
            $targetLang = $aliases[$rawLangStr] ?? $rawLangStr;
        }

        if (file_exists(OPENVK_ROOT . "/locales/$targetLang.strings")) {
            $GLOBALS["__ovk_api_lang"] = $targetLang;
        }
    }

    public function renderRouteSingle(string $method): void
    {
        $this->decompressRequestBody();
        $method = rtrim($method, '.');
        if (str_contains($method, '.')) {
            [$object, $action] = explode('.', $method, 2);
            $this->renderRoute($object, $action);
        } else {
            $this->renderRoute("", $method);
        }
    }

    private function decompressRequestBody(): void
    {
        if (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "POST") {
            return;
        }

        $encoding = strtolower($_SERVER["HTTP_CONTENT_ENCODING"] ?? "");
        if (strpos($encoding, "gzip") === false) {
            return;
        }

        $raw = @file_get_contents("php://input");
        if ($raw === false || $raw === "") {
            return;
        }

        // Guard against decompression bombs: cap the compressed input and stream-inflate
        // with a hard ceiling on the decompressed size, bailing out before a malicious
        // payload is ever fully materialised in memory.
        $maxCompressed   = 8 * 1024 * 1024;   // 8 MiB gzip input
        $maxDecompressed = 16 * 1024 * 1024;  // 16 MiB decompressed ceiling
        if (strlen($raw) > $maxCompressed) {
            return;
        }

        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            return;
        }

        $decoded = "";
        $offset  = 0;
        $length  = strlen($raw);
        $step    = 8192;

        while ($offset < $length) {
            $chunk   = substr($raw, $offset, $step);
            $offset += $step;
            $flush   = $offset >= $length ? ZLIB_FINISH : ZLIB_NO_FLUSH;

            $piece = inflate_add($context, $chunk, $flush);
            if ($piece === false) {
                return;
            }

            $decoded .= $piece;
            if (strlen($decoded) > $maxDecompressed) {
                return;
            }
        }

        $contentType = strtolower($_SERVER["CONTENT_TYPE"] ?? "");
        if (strpos($contentType, "application/json") !== false) {
            $parsed = json_decode($decoded, true);
        } else {
            $parsed = [];
            parse_str($decoded, $parsed);
        }

        if (is_array($parsed)) {
            $_POST = array_merge($_POST, $parsed);
            $_REQUEST = array_merge($_REQUEST, $parsed);
        }
    }

    public function renderRoute(string $object, string $method): void
    {
        $this->decompressRequestBody();
        $this->currentObject = $object;
        $this->currentMethod = $method;

        if (strtolower($object) === "execute") {
            $this->renderExecute($method);
            return;
        }

        $callback = $this->queryParam("callback");
        [$identity, $platform] = $this->resolveIdentity($object, $method);

        // batch.call executes several API methods in a single request (used by VK Messenger clients).
        if (strtolower($object) === "batch" && strtolower($method) === "call") {
            $rawInputBatch = file_get_contents("php://input");
            $jsonInputBatch = !empty($rawInputBatch) ? @json_decode($rawInputBatch, true) : null;
            $requestParams = is_array($jsonInputBatch) ? array_merge($_REQUEST, $jsonInputBatch) : $_REQUEST;
            $this->setupApiLanguage($requestParams);

            $calls = $requestParams["requests"] ?? $requestParams["calls"] ?? $requestParams["methods"] ?? null;
            if (is_string($calls)) {
                $calls = json_decode($calls, true);
            }

            $responses = [];
            if (is_array($calls)) {
                foreach ($calls as $call) {
                    if (!is_array($call)) {
                        continue;
                    }

                    $callId = (string) ($call["id"] ?? "");
                    $callMethod = ltrim((string) ($call["method"] ?? $call["name"] ?? ""), "/");
                    $callParams = $call["params"] ?? $call["args"] ?? [];
                    if (is_string($callParams)) {
                        $callParams = json_decode($callParams, true) ?: [];
                    }
                    if (!is_array($callParams)) {
                        $callParams = [];
                    }

                    $subObject = "";
                    $subMethod = $callMethod;
                    if (strpos($callMethod, ".") !== false) {
                        [$subObject, $subMethod] = explode(".", $callMethod, 2);
                    }

                    try {
                        $subHasRss = false;
                        $subResult = $this->callAPIMethod($subObject, $subMethod, array_merge($requestParams, $callParams), $identity, $platform, $subHasRss);
                        $responses[] = ["id" => $callId, "body" => ["response" => $subResult]];
                    } catch (APIErrorException $ex) {
                        $responses[] = ["id" => $callId, "error" => ["error_code" => $ex->getCode(), "error_msg" => $ex->getMessage()]];
                    } catch (\Throwable $ex) {
                        $responses[] = ["id" => $callId, "error" => ["error_code" => 1, "error_msg" => $ex->getMessage()]];
                    }
                }
            }

            $this->packMessage(["response" => ["responses" => $responses], "responses" => $responses], $callback);
            return;
        }

        $has_rss = false;
        try {
            $rawInput = file_get_contents("php://input");
            $jsonInput = !empty($rawInput) ? @json_decode($rawInput, true) : null;
            $requestParams = is_array($jsonInput) ? array_merge($_REQUEST, $jsonInput) : $_REQUEST;
            $this->setupApiLanguage($requestParams);
            $res = $this->callAPIMethod($object, $method, $requestParams, $identity, $platform, $has_rss);
        } catch (APIErrorException $ex) {
            $this->fail($ex->getCode(), $ex->getMessage(), $object, $method);
        }

        $result = null;

        if ($this->queryParam("rss") == '1' && $has_rss) {
            $feed = new \Bhaktaraz\RSSGenerator\Feed();
            $res->appendTo($feed);

            $result = strval($feed);

            header("Content-Type: application/rss+xml;charset=UTF-8");
        } else {
            $result = [
                "response" => $res,
            ];

            $this->packMessage($result, $callback);
        }
    }

    public function renderApiPHP(): void
    {
        $this->decompressRequestBody();
        $rawInput = file_get_contents("php://input");
        $jsonInput = !empty($rawInput) ? @json_decode($rawInput, true) : null;
        $requestParams = is_array($jsonInput) ? array_merge($_REQUEST, $jsonInput) : $_REQUEST;

        $version = (string) ($requestParams["v"] ?? "3.0");
        $this->processVKAPIVersion($version);
        $this->setupApiLanguage($requestParams);

        $format = strtolower((string) ($requestParams["format"] ?? "json"));
        $callback = $requestParams["callback"] ?? $this->queryParam("callback");
        if ($callback && !preg_match('/^[a-zA-Z0-9_$.]+$/', $callback)) {
            $callback = null;
        }

        $method = $requestParams["method"] ?? null;
        if (empty($method) || !is_string($method)) {
            $this->failApiPHP(100, "Required parameter 'method' missing.", "", $requestParams, $format, $callback);
        }

        $method = trim($method);

        if (strtolower($method) === "execute") {
            $this->renderExecute(null);
            return;
        }

        if (str_starts_with(strtolower($method), "execute.")) {
            $procedure = substr($method, 8);
            $this->renderExecute($procedure);
            return;
        }

        $lowerMethod = strtolower($method);
        if ($lowerMethod === 'getgroupsfull') {
            $method = 'groups.get';
            $requestParams['extended'] = 1;
        } else {
            $legacyMethodAliases = [
                'getprofiles'       => 'users.get',
                'getuserinfo'       => 'users.get',
                'getservertime'     => 'utils.getServerTime',
                'getcounters'       => 'account.getCounters',
                'getgroups'         => 'groups.get',
                'getfriends'        => 'friends.get',
                'getphotos'         => 'photos.get',
                'getaudios'         => 'audio.get',
                'getaudio'          => 'audio.get',
                'getmessages'       => 'messages.get',
                'getwall'           => 'wall.get',
                'getstatus'         => 'status.get',
                'setstatus'         => 'status.set',
                'getusersettings'   => 'account.getAppPermissions',
                'getapppermissions' => 'account.getAppPermissions',
                'getvariable'       => 'storage.get',
                'setvariable'       => 'storage.set',
            ];

            if (isset($legacyMethodAliases[$lowerMethod])) {
                $method = $legacyMethodAliases[$lowerMethod];
            }
        }

        if (!str_contains($method, ".")) {
            $this->failApiPHP(3, "Unknown method passed.", $method, $requestParams, $format, $callback);
        }

        [$object, $action] = explode(".", $method, 2);
        if (empty($object) || empty($action)) {
            $this->failApiPHP(3, "Unknown method passed.", $method, $requestParams, $format, $callback);
        }

        $explicitToken = $requestParams["access_token"] ?? $requestParams["sid"] ?? null;
        [$identity, $platform, $clientId] = $this->resolveIdentity($object, $action, $explicitToken);

        $reqAppId = $requestParams["client_id"] ?? $requestParams["api_id"] ?? null;
        if (!empty($reqAppId) && is_numeric($reqAppId)) {
            $clientId ??= (int) $reqAppId;
            if (empty($platform)) {
                $c = \openvk\VKAPI\ClientRegistry::resolve($clientId);
                if ($c && !empty($c['tag'])) {
                    $platform = $c['tag'];
                }
            }
        }

        $has_rss = false;
        try {
            $res = $this->callAPIMethod($object, $action, $requestParams, $identity, $platform, $has_rss, $clientId);
        } catch (APIErrorException $ex) {
            $this->failApiPHP($ex->getCode(), $ex->getMessage(), "$object.$action", $requestParams, $format, $callback);
        }

        if ($format === "xml") {
            $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><response></response>');
            $this->arrayToXml($res, $xml);
            header("Content-Type: application/xml; charset=UTF-8");
            exit($xml->asXML());
        }

        $result = json_encode([
            "response" => $res,
        ], JSON_UNESCAPED_UNICODE);

        if ($result === false) {
            $result = json_encode(["response" => null]);
        }

        if ($callback) {
            $result = $callback . '(' . $result . ');';
            header('Content-Type: application/javascript; charset=UTF-8');
        } else {
            header("Content-Type: application/json; charset=UTF-8");
        }

        $size = strlen($result);
        header("Content-Length: $size");
        exit($result);
    }

    private function failApiPHP(
        int $code,
        string $message,
        string $method,
        array $params,
        string $format = "json",
        ?string $callback = null
    ): void {
        $this->processVKAPIVersion("3.0");

        $requestParamsList = [];
        if (!empty($method)) {
            $requestParamsList[] = [
                "key"   => "method",
                "value" => $method,
            ];
        }

        $sensitive = ["password", "secret", "sig"];
        foreach ($params as $k => $v) {
            if ($k === "method" || in_array(strtolower((string) $k), $sensitive, true)) {
                continue;
            }
            if (is_scalar($v) || is_null($v)) {
                $requestParamsList[] = [
                    "key"   => (string) $k,
                    "value" => (string) ($v ?? ""),
                ];
            }
        }

        $errorPayload = [
            "error_code"     => $code,
            "error_msg"      => $message,
            "request_params" => $requestParamsList,
        ];

        if ($format === "xml") {
            $xml = new \SimpleXMLElement('<?xml version="1.0" encoding="utf-8"?><error></error>');
            $xml->addChild("error_code", (string) $code);
            $xml->addChild("error_msg", htmlspecialchars($message, ENT_XML1, "UTF-8"));
            $paramsNode = $xml->addChild("request_params");
            foreach ($requestParamsList as $param) {
                $paramNode = $paramsNode->addChild("param");
                $paramNode->addChild("key", htmlspecialchars($param["key"], ENT_XML1, "UTF-8"));
                $paramNode->addChild("value", htmlspecialchars($param["value"], ENT_XML1, "UTF-8"));
            }
            header("Content-Type: application/xml; charset=UTF-8");
            exit($xml->asXML());
        }

        $payload = json_encode([
            "error" => $errorPayload,
        ], JSON_UNESCAPED_UNICODE);

        if ($callback) {
            $payload = $callback . '(' . $payload . ');';
            header("HTTP/1.1 200 OK");
            header('Content-Type: application/javascript; charset=UTF-8');
        } else {
            header("HTTP/1.1 200 OK");
            header("Content-Type: application/json; charset=UTF-8");
        }

        $size = strlen($payload);
        header("Content-Length: $size");
        exit($payload);
    }

    private function arrayToXml(mixed $data, \SimpleXMLElement &$xmlNode): void
    {
        if (is_object($data)) {
            $data = (array) $data;
        }

        if (!is_array($data)) {
            $xmlNode[0] = (string) $data;
            return;
        }

        foreach ($data as $key => $value) {
            $nodeName = is_numeric($key) ? "item" : (string) $key;
            if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_\-]*$/', $nodeName) !== 1) {
                $nodeName = "item";
            }

            if (is_array($value) || is_object($value)) {
                $subNode = $xmlNode->addChild($nodeName);
                $this->arrayToXml($value, $subNode);
            } else {
                $xmlNode->addChild($nodeName, htmlspecialchars((string) ($value ?? ""), ENT_XML1, "UTF-8"));
            }
        }
    }

    public function renderExecute(?string $procedure = null): void
    {
        $this->currentObject = "execute";
        $this->currentMethod = $procedure ?? "";

        $this->setupApiLanguage();

        $callback = $this->queryParam("callback");

        $jsonData = null;
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $rawInput = file_get_contents('php://input');
            if (!empty($rawInput)) {
                $decoded = json_decode($rawInput, true);
                if (is_array($decoded)) {
                    $jsonData = $decoded;
                }
            }
        }

        $explicitToken = $this->requestParam("access_token") ?? $this->requestParam("sid") ?? ($jsonData["access_token"] ?? null) ?? ($jsonData["sid"] ?? null);
        [$identity, $platform, $clientId] = $this->resolveIdentity("execute", $procedure ?? "", $explicitToken);

        $reqClient = $this->requestParam("client_name") ?? ($jsonData["client_name"] ?? null);
        $reqAppId  = $this->requestParam("client_id") ?? $this->requestParam("api_id") ?? ($jsonData["client_id"] ?? null) ?? ($jsonData["api_id"] ?? null);
        if (!empty($reqClient) || !empty($reqAppId)) {
            $c = \openvk\VKAPI\ClientRegistry::resolve(!empty($reqAppId) ? $reqAppId : $reqClient);
            if (!empty($reqClient)) {
                $platform = $reqClient;
            } elseif ($c && !empty($c['tag'])) {
                $platform = $c['tag'];
            }
            if (!empty($reqAppId) && is_numeric($reqAppId)) {
                $clientId = (int) $reqAppId;
            } elseif ($c && !empty($c['id'])) {
                $clientId = $c['id'];
            }
        }

        if (empty($procedure)) {
            $procedure = $this->requestParam("procedure") ?? ($jsonData["procedure"] ?? null);
        }

        $code = $this->requestParam("code") ?? ($jsonData["code"] ?? null);

        if (!empty($procedure)) {
            $funcV = $this->requestParam("func_v") ?? ($jsonData["func_v"] ?? null);
            $procPath = $this->resolveProcedurePath($procedure, $platform, $clientId, $funcV);
            if (!$procPath) {
                $this->fail(3, "Unknown method passed.", "execute", $procedure);
            }

            $code = file_get_contents($procPath);
        }

        if (is_null($code)) {
            $this->fail(100, "Required parameter 'code' missing.", "execute", $procedure ?? "");
        }

        $reserved = ["code", "access_token", "callback", "auth_mechanism", "_csrf", "requestPort", "procedure"];
        $args     = [];

        $castArg = function ($val) use (&$castArg) {
            if (is_array($val)) {
                return array_map($castArg, $val);
            }
            if (is_string($val)) {
                if (preg_match('/^-?(0|[1-9]\d*)$/', $val)) {
                    return (int) $val;
                }
                if (preg_match('/^-?(0|[1-9]\d*)\.\d+$/', $val)) {
                    return (float) $val;
                }
                if ($val === "true") {
                    return true;
                }
                if ($val === "false") {
                    return false;
                }
            }
            return $val;
        };

        if (is_array($jsonData)) {
            foreach ($jsonData as $key => $value) {
                if (!in_array($key, $reserved, true)) {
                    $args[$key] = $value;
                }
            }
        }

        foreach ($_REQUEST as $key => $value) {
            if (!in_array($key, $reserved, true) && !array_key_exists($key, $args)) {
                $args[$key] = $castArg($value);
            }
        }

        $this->processVKAPIVersion();

        try {
            $tokens = (new \openvk\VKAPI\VKScript\Lexer($code))->tokenize();
            $ast    = (new \openvk\VKAPI\VKScript\Parser($tokens))->parse();

            $interpreter = new \openvk\VKAPI\VKScript\Interpreter(
                function (string $object, string $method, array $params) use ($identity, $platform, $clientId) {
                    $hasRss = false;
                    return $this->callAPIMethod($object, $method, $params, $identity, $platform, $hasRss, $clientId);
                },
                $args
            );

            $res    = $interpreter->run($ast);
            $errors = $interpreter->getExecuteErrors();
        } catch (APIErrorException $ex) {
            $this->fail($ex->getCode(), $ex->getMessage(), "execute", $procedure ?? "");
        }

        $payload = ["response" => $res];
        if ((is_array($res) && isset($res['fo'])) || (is_object($res) && isset($res->fo))) {
            $payload['fo'] = is_array($res) ? $res['fo'] : $res->fo;
        }
        if (!empty($errors)) {
            $payload["execute_errors"] = $errors;
        }

        $result = json_encode($payload);
        if ($result === false) {
            $result = "{}";
        }
        if ($callback) {
            if (!preg_match('/^[a-zA-Z0-9_$.]+$/', $callback)) {
                $callback = null;
            }
        }

        if ($callback) {
            $result = $callback . '(' . $result . ');';
            header('Content-Type: application/javascript');
        } else {
            header("Content-Type: application/json");
        }

        $size = strlen($result);
        header("Content-Length: $size");

        exit($result);
    }

    public function renderTokenLogin(): void
    {
        if (!in_array($this->requestParam("grant_type"), ["password", "phone_confirmation_sid", "phone_confirmation"], true)) {
            $this->fail(7, "Invalid grant type", "internal", "acquireToken");
        } elseif (is_null($this->requestParam("username")) || is_null($this->requestParam("password"))) {
            $this->fail(100, "Password and username not passed", "internal", "acquireToken");
        }

        $chUser = DB::i()->getContext()->table("ChandlerUsers")->where("login", $this->requestParam("username"))->fetch();
        if (!$chUser) {
            $this->fail(28, "Invalid username or password", "internal", "acquireToken");
        }

        $auth = Authenticator::i();
        if (!$auth->verifyCredentials($chUser->id, $this->requestParam("password"))) {
            $this->fail(28, "Invalid username or password", "internal", "acquireToken");
        }

        $uId  = $chUser->related("profiles.user")->fetch()->id;
        $user = (new Users())->get($uId);

        if (!$user->isActivated() && OPENVK_ROOT_CONF['openvk']['preferences']['security']['requireEmail'] === true) {
            $this->fail(7, "Access denied", "internal", "acquireToken");
        }

        $platform     = $this->requestParam("client_name");
        $platform   ??= $this->resolveAppIdToString($this->requestParam("client_id"));
        $rawClientId  = $this->requestParam("client_id");
        $rawClient    = $this->requestParam("client_name");
        $clientInfo   = \openvk\VKAPI\ClientRegistry::resolve(!empty($rawClientId) ? $rawClientId : $rawClient);

        $platform     = $rawClient;
        if (empty($platform) && $clientInfo) {
            $platform = $clientInfo['tag'];
        }
        $clientId     = !empty($rawClientId) && is_numeric($rawClientId) ? (int) $rawClientId : ($clientInfo['id'] ?? null);

        $code = $this->requestParam("code");
        if ($user->is2faEnabled() && !($code === (new Totp())->GenerateToken(Base32::decode($user->get2faSecret())) || $user->use2faBackupCode((int) $code))) {
            if (empty($code)) {
                $data = (object) [
                    "login" => $this->requestParam("username"),
                    "password" => $this->requestParam("password"),
                    "client_name" => $platform,
                ];
                $this->twofaFail($user->getId(), json_encode($data));
            } else {
                $this->fail(28, "Invalid 2FA code", "internal", "acquireToken");
            }
        }

        $token        = null;
        $tokenIsStale = true;
        $acceptsStale = $this->requestParam("accepts_stale");
        if ($acceptsStale == "1") {
            if (is_null($platform)) {
                $this->fail(101, "accepts_stale can only be used with explicitly set client_name", "internal", "acquireToken");
            }

            $token = (new APITokens())->getStaleByUser($uId, $platform);
        }

        if (is_null($token)) {
            $tokenIsStale = false;

            $token = new APIToken();
            $token->setUser($user);
            if (!empty($clientId)) {
                $token->setClientId((int) $clientId);
            }
            $token->setPlatform($platform ?? (new WhichBrowser\Parser(getallheaders()))->toString());
            $token->save();
        }

        $this->packMessage([
            "access_token" => $token->getFormattedToken(),
            "expires_in"   => 0,
            "user_id"      => $uId,
            "is_stale"     => $tokenIsStale,
            "secret"       => "super_secret_value",
        ]);
    }

    public function renderOAuthLogin()
    {
        $this->assertUserLoggedIn();

        $client  = $this->queryParam("client_name");
        $postmsg = $this->queryParam("prefers_postMessage") ?? '0';
        $stale   = $this->queryParam("accepts_stale") ?? '0';
        $origin  = null;
        $url     = $this->queryParam("redirect_uri");
        $responseType = $this->queryParam("response_type") ?? 'php';

        if (!empty($this->queryParam("client_id")) && empty($client)) {
            $client = $this->resolveAppIdToString($this->queryParam("client_id"));
        }

        if (is_null($url) || is_null($client)) {
            exit("<b>Error:</b> redirect_uri and client_name (or client_id) params are required.");
        }

        if ($url != "about:blank") {
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                exit("<b>Error:</b> Invalid URL passed to redirect_uri.");
            }

            $parsedUrl = (object) parse_url($url);
            if ($parsedUrl->scheme != 'https' && $parsedUrl->scheme != 'http') {
                exit("<b>Error:</b> redirect_uri should either point to about:blank or to a web resource.");
            }

            $origin = "$parsedUrl->scheme://$parsedUrl->host";
            if (!is_null($parsedUrl->port ?? null)) {
                $origin .= ":$parsedUrl->port";
            }

            $url .= strpos($url, '?') === false ? '?' : '&';
        } else {
            $url .= "#";
            if ($postmsg == '1') {
                exit("<b>Error:</b> prefers_postMessage can only be set if redirect_uri is not about:blank");
            }
        }

        if (!in_array($responseType, ['php', 'token'])) {
            exit("<b>Error:</b> response_type can equal 'php' or 'token' only.");
        }

        $this->template->clientName     = $client;
        $this->template->usePostMessage = $postmsg == '1';
        $this->template->acceptsStale   = $stale == '1';
        $this->template->origin         = $origin;
        $this->template->redirectUri    = $url;
        $this->template->responseType   = $responseType;
    }

    public function renderTwoFactorLogin()
    {
        $base64 = $this->requestParam("data");
        if (empty($base64)) {
            exit("<b>Error:</b> Empty request.");
        }

        $decoded = base64_decode($base64);

        if ($decoded == false) {
            exit("<b>Error:</b> Invalid base64 data.");
        }

        $parsed = json_decode($decoded);

        if (!is_array($parsed) && empty($parsed->login) && empty($parsed->password) && empty($parsed->client_name)) {
            exit("<b>Error:</b> Invalid login data.");
        }

        $chUser = DB::i()->getContext()->table("ChandlerUsers")->where("login", $parsed->login)->fetch();
        if (!$chUser) {
            exit("<b>Error:</b> Invalid login and password.");
        }

        $auth = Authenticator::i();
        if (!$auth->verifyCredentials($chUser->id, $parsed->password)) {
            exit("<b>Error:</b> Invalid login and password.");
        }

        $uId  = $chUser->related("profiles.user")->fetch()->id;
        $user = (new Users())->get($uId);
        $platform = $parsed->client_name;

        $this->template->base64 = $base64;
        $this->template->platform = $platform;

        $clientInfo = \openvk\VKAPI\ClientRegistry::resolve($platform);
        $clientId = $clientInfo['id'] ?? null;

        $code = $this->requestParam("code");
        if ($user->is2faEnabled() && empty($code)) {
            // intended
        } elseif ($user->is2faEnabled() && !empty($code)) {
            if ($code === (new Totp())->GenerateToken(Base32::decode($user->get2faSecret())) || !empty($user->use2faBackupCode((int) $code))) {
                $token = new APIToken();
                $token->setUser($user);
                $token->setPlatform($platform ?? "api"); // since this is a browser we will just throw "api"
                if (!empty($clientId)) {
                    $token->setClientId((int) $clientId);
                }
                $token->save();
                $this->redirect('/blank.html#access_token=' . $token->getFormattedToken() . '&expires_in=0&user_id=' . $uId);
            } else {
                $this->flashFail("err", tr('incorrect_code'), tr('incorrect_2fa_code'));
            }
        } else {
            $token = new APIToken();
            $token->setUser($user);
            if (!empty($clientId)) {
                $token->setClientId((int) $clientId);
            }
            $token->setPlatform($platform ?? "api");
            $token->save();
            $this->redirect('/blank.html#access_token=' . $token->getFormattedToken() . '&expires_in=0&user_id=' . $uId);
        }
    }

    private function resolveAppIdToString(?string $id = ""): ?string
    {
        if (empty($id)) {
            return "unknown";
        }

        $client = \openvk\VKAPI\ClientRegistry::resolve($id);
        if ($client && !empty($client['tag'])) {
            return $client['tag'];
        }

        return "unknown";
    }

    private function resolveProcedurePath(string $procedure, ?string $platform = null, mixed $clientId = null, mixed $funcV = null): ?string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $procedure)) {
            return null;
        }

        $baseDir = dirname(__DIR__, 2) . '/VKAPI/Procedures';
        $baseReal = realpath($baseDir);
        if (!$baseReal || !is_dir($baseReal)) {
            return null;
        }

        $candidates = \openvk\VKAPI\ClientRegistry::getFolderCandidates($platform, $clientId);

        $existingSubdirs = [];
        foreach (scandir($baseReal) as $item) {
            if ($item !== '.' && $item !== '..' && is_dir($baseReal . '/' . $item)) {
                $existingSubdirs[] = $item;
            }
        }

        $filenames = [];
        if (!empty($funcV) && preg_match('/^[0-9]+$/', (string) $funcV)) {
            $filenames[] = $procedure . '.v' . $funcV . '.vks';
        }
        $filenames[] = $procedure . '.vks';

        foreach ($candidates as $candidate) {
            $matchedDir = null;
            $directPath = $baseReal . '/' . $candidate;
            if (is_dir($directPath)) {
                $matchedDir = $candidate;
            } else {
                foreach ($existingSubdirs as $subdir) {
                    if (strcasecmp($subdir, $candidate) === 0 || strcasecmp(str_replace([' ', '-'], '_', $subdir), str_replace([' ', '-'], '_', $candidate)) === 0) {
                        $matchedDir = $subdir;
                        break;
                    }
                }
            }

            if ($matchedDir !== null) {
                foreach ($filenames as $fn) {
                    $testPath = $baseReal . '/' . $matchedDir . '/' . $fn;
                    if (file_exists($testPath)) {
                        $real = realpath($testPath);
                        if ($real && str_starts_with($real, $baseReal . DIRECTORY_SEPARATOR)) {
                            return $real;
                        }
                    }
                }
            }
        }

        foreach ($filenames as $fn) {
            $rootPath = $baseReal . '/' . $fn;
            if (file_exists($rootPath)) {
                $real = realpath($rootPath);
                if ($real && str_starts_with($real, $baseReal . DIRECTORY_SEPARATOR)) {
                    return $real;
                }
            }
        }

        return null;
    }

    private function packMessage($message, ?string $callback = null): string
    {
        $format = $_SERVER['HTTP_X_RESPONSE_FORMAT'] ?? null;
        if ($format == 'msgpack') {
            header("Content-Type: application/x-msgpack");
            $packer = new Packer();
            exit($packer->pack($message));
        } elseif ($callback) {
            header("Content-Type: application/javascript");
            exit($callback . "(" . json_encode($message) . ");");
        } else {
            header("Content-Type: application/json");
            exit(json_encode($message));
        }
    }

    /*
     * This is the way to get around some App Store copyright rules
     * for (maybe) official and third party apps, something
     * Durov's team maybe did when their app was gone from App Store
     * in 2014. Now it's deleted via EU sanctions, but that's
     * another story to tell.
     */
    private function isMusicAvailable(int $id): bool
    {
        return (bool) !in_array($id, OPENVK_ROOT_CONF["openvk"]["preferences"]["music"]["notAvailableFor"] ?? []);
    }

    public function renderGetAnonymToken(): void
    {
        header("Content-Type: application/json");
        $token = "anonym_" . bin2hex(random_bytes(24));
        exit(json_encode(["token" => $token, "expired_at" => time() + 31536000]));
    }
}
