<?php

declare(strict_types=1);

namespace openvk\Web\Presenters;

use Nette\InvalidStateException;
use openvk\Web\Util\Sms;
use openvk\Web\Themes\Themepacks;
use openvk\Web\Models\Entities\{Photo, Post, EmailChangeVerification, User};
use openvk\Web\Models\Privacy\PrivacySettings;
use openvk\Web\Models\Entities\Notifications\{CoinsTransferNotification, RatingUpNotification};
use openvk\Web\Models\Repositories\{Users, Clubs, Albums, Videos, Notes, Vouchers, EmailChangeVerifications, Audios, Faves};
use openvk\Web\Models\Exceptions\InvalidUserNameException;
use openvk\Web\Util\Validator;
use Chandler\Security\Authenticator;
use lfkeitel\phptotp\{Base32, Totp};
use chillerlan\QRCode\{QRCode, QROptions};
use Nette\Database\UniqueConstraintViolationException;
use EasyRdf\{Graph, RdfNamespace};

final class UserPresenter extends OpenVKPresenter
{
    private $users;
    public $deactivationTolerant = false;
    protected $presenterName = "user";

    public function __construct(Users $users)
    {
        $this->users = $users;

        parent::__construct();
    }

    public function renderView(int $id): void
    {
        $user = $this->users->get($id);

        if (!$user) {
            $this->notFound();
        }

        $this->template->canSendFriendRequest = $user->canReceiveFriendRequestsFrom($this->user->identity);
        $moderationView = $user->isReadOnlyFor($this->user->identity);

        if (!$moderationView && ($user->isDeleted() || !$user->canBeViewedBy($this->user->identity))) {
            if ($user->isDeactivated()) {
                $this->template->_template = "User/deactivated.latte";

                $this->template->user = $user;
            } elseif (!is_null($user) && $user->isBanned()) {
                $this->template->_template = "User/banned.latte";

                $this->template->user = $user;
            } elseif (!is_null($user) && $user->isDeleted()) {
                $this->template->_template = "User/deleted.latte";
            } elseif ($this->user->identity && $this->user->identity->isBlacklistedBy($user)) {
                $this->template->_template = "User/blacklisted.latte";

                $this->template->blacklist_status = $user->isBlacklistedBy($this->user->identity);
                $this->template->ignore_status = $user->isIgnoredBy($this->user->identity);
                $this->template->user = $user;
            } elseif ($user->isBlacklistedBy($this->user->identity)) {
                $this->template->_template = "User/blacklisted_pov.latte";

                $this->template->ignore_status = $user->isIgnoredBy($this->user->identity);
                $this->template->user = $user;
            } elseif (!$user->canBeViewedBy($this->user->identity)) {
                $this->template->_template = "User/private.latte";

                $this->template->user = $user;
            }
        } else {
            $this->template->moderationView = $moderationView;
            $this->template->avatarAlbum = (new Albums())->getUserAvatarAlbum($user);
            $this->template->albums      = array_values(array_filter(iterator_to_array((new Albums())->getUserAlbums($user)), function ($album) {
                return !$album->isCreatedBySystem();
            }));
            $this->template->albumsCount = count($this->template->albums);
            $this->template->videos      = (new Videos())->getByUser($user, 1, 2);
            $this->template->videosCount = (new Videos())->getUserVideosCount($user);
            $this->template->notes       = (new Notes())->getUserNotes($user, 1, 4);
            $this->template->notesCount  = (new Notes())->getUserNotesCount($user);
            $this->template->audios      = (new Audios())->getRandomThreeAudiosByEntityId($user->getId());
            $this->template->audiosCount = (new Audios())->getUserCollectionSize($user);
            $this->template->audioStatus = $user->getCurrentAudioStatus();
            $this->template->additionalFields = $user->getAdditionalFields(true);

            $this->template->user = $user;

            if ($id !== $this->user->id) {
                $this->template->ignore_status = $user->isIgnoredBy($this->user->identity);
                $this->template->blacklist_status = $user->isBlacklistedBy($this->user->identity);
            }
        }
    }

    public function renderFOAF(): void
    {
        if ($this->queryParam("id")) {
            $user = $this->users->get(intval($this->queryParam("id")));
        }

        if (!$user || ($user->isDeleted() && !$user->canBeViewedBy($this->user->identity))) {
            $this->notFound();
            exit();
        }

        if ($user->getPronouns() == 0) {
            $gender = "male";
        } elseif ($user->getPronouns() == 1) {
            $gender = "female";
        } else {
            $gender = "non-binary";
        }

        $regDate = $user->getRegistrationTime()->format("Y-m-d\TH:i:sP", true);

        RdfNamespace::set('ya', 'http://blogs.yandex.ru/schema/foaf/');

        $graph = new Graph();
        $person = $graph->resource('https://xmlns.com/foaf/spec/', 'foaf:Person');
        $person->addResource('ya', "http://blogs.yandex.ru/schema/foaf/");
        $person->set('foaf:name', $user->getCanonicalName());
        $person->set('foaf:gender', $gender);
        $person->set('ya:created', $regDate);
        if ($user->canBeViewedBy($this->user->identity)) {
            $person->set('ya:subscribersCount', $user->getRequestsCount());
            $person->set('ya:subscribedToCount', $user->getSubscriptionsCount());
        }

        $rdfxml = $graph->serialise('rdfxml');
        // костыли
        $rdfxml = str_replace(
            '<ya:created>' . $regDate . '</ya:created>',
            '<ya:created dc:date="' . htmlspecialchars($regDate) . '"/>',
            $rdfxml
        );
        header('Content-Type: application/rdf+xml');
        echo $rdfxml;
        exit();
    }

    public function renderFriends(int $id): void
    {
        $this->assertUserLoggedIn();

        $user = $this->users->get($id);
        $page = max(1, (int) ($this->queryParam("p") ?: 1));
        if (!$user) {
            $this->notFound();
        } elseif (!$user->getPrivacyPermission('friends.read', $this->user->identity ?? null)) {
            $this->flashFail("err", tr("forbidden"), tr("forbidden_comment"));
        } else {
            $this->template->user = $user;
        }

        $this->template->act = in_array($this->queryParam("act"), [
            "incoming", "outcoming", "friends", "common", "online", "recommended",
        ]) ? $this->queryParam("act")
            : "friends";

        $this->template->page = $page;

        if (!is_null($this->user->identity)) {
            if (!in_array($this->template->act, ["friends", "common", "online"]) && $this->user->id !== $id) {
                $name = $user->getFullName();
                $this->flash("err", tr("error_access_denied_short"), tr("error_viewing_subs", $name));

                $this->redirect($user->getURL());
            }
        }

        if ($this->template->act === "common" && is_null($this->user->identity)) {
            $this->template->act = "friends";
        }

        switch ($this->template->act) {
            case "incoming":
                $iterator = $user->getRequests($page);
                $count    = $user->getRequestsCount();
                break;
            case "outcoming":
                $iterator = $user->getSubscriptions($page);
                $count    = $user->getSubscriptionsCount();
                break;
            case "followers":
                $iterator = $user->getFollowers($page);
                $count    = $user->getFollowersCount();
                break;
            case "online":
                $iterator = $user->getFriendsOnline($page);
                $count    = $user->getFriendsOnlineCount();
                break;
            case "common":
                $iterator = $user->getCommonFriends($this->user->identity, $page);
                $count    = $user->getCommonFriendsCount($this->user->identity);
                break;
            case "recommended":
                $iterator = $user->getRecommendedFriends();
                $count    = 0; // имхо, нет смысла показывать
                break;
            default:
                $iterator = $user->getFriends($page);
                $count    = $user->getFriendsCount();
                break;
        }
        $this->template->iterator = iterator_to_array($iterator);
        $this->template->count = $count;
    }

    public function renderGroups(int $id): void
    {
        $this->assertUserLoggedIn();

        $user = $this->users->get($id);
        if (!$user) {
            $this->notFound();
        } elseif (!$user->getPrivacyPermission('groups.read', $this->user->identity ?? null)) {
            $this->flashFail("err", tr("forbidden"), tr("forbidden_comment"));
        } else {
            if ($this->queryParam("act") === "managed" && $this->user->id !== $user->getId()) {
                $this->flashFail("err", tr("forbidden"), tr("forbidden_comment"));
            }

            $this->template->user = $user;
            $this->template->page = max(1, (int) ($this->queryParam("p") ?: 1));
            $this->template->admin = $this->queryParam("act") == "managed";
            $this->template->count = $user->getClubCount($this->template->admin);
        }
    }

    public function renderEvents(int $id): void
    {
        $this->assertUserLoggedIn();

        $user = $this->users->get($id);
        if (!$user) {
            $this->notFound();
        } elseif (!$user->getPrivacyPermission('groups.read', $this->user->identity ?? null)) {
            $this->flashFail("err", tr("forbidden"), tr("forbidden_comment"));
        } else {
            if ($this->queryParam("act") === "managed" && $this->user->id !== $user->getId()) {
                $this->flashFail("err", tr("forbidden"), tr("forbidden_comment"));
            }

            $this->template->user = $user;
            $this->template->page = max(1, (int) ($this->queryParam("p") ?: 1));
            $this->template->admin = $this->queryParam("act") == "managed";
            $this->template->count = $user->getEventsCount($this->template->admin);
        }
    }

    public function renderPinClub(): void
    {
        $this->assertUserLoggedIn();

        $club = (new Clubs())->get((int) $this->queryParam("club"));
        if (!$club) {
            $this->notFound();
        }

        if (!$club->canBeModifiedBy($this->user->identity ?? null)) {
            $this->flashFail("err", tr("error_access_denied_short"), tr("error_access_denied"), null, true);
        }

        $isClubPinned = $this->user->identity->isClubPinned($club);
        if (!$isClubPinned && $this->user->identity->getPinnedClubCount() > 10) {
            $this->flashFail("err", tr("error"), tr("error_max_pinned_clubs"), null, true);
        }

        if ($club->getOwner()->getId() === $this->user->identity->getId()) {
            $club->setOwner_Club_Pinned(!$isClubPinned);
            $club->save();
        } else {
            $manager = $club->getManager($this->user->identity);
            if (!is_null($manager)) {
                $manager->setClub_Pinned(!$isClubPinned);
                $manager->save();
            }
        }

        $this->returnJson([
            "success" => true,
        ]);
    }

    public function renderEdit(): void
    {
        $this->assertUserLoggedIn();

        $id = $this->user->id; #TODO: when ACL'll be done, allow admins to edit users via ?GUID=(chandler guid)

        if (!$id) {
            $this->notFound();
        }

        $user = $this->users->get($id);
        if ($_SERVER["REQUEST_METHOD"] === "POST") {
            $this->willExecuteWriteAction($_GET['act'] === "status");

            if ($_GET['act'] === "main" || $_GET['act'] == null) {
                try {
                    $user->setFirst_Name(is_empty_str($this->postParam("first_name")) ? $user->getFirstName() : $this->postParam("first_name"));
                    $user->setLast_Name(is_empty_str($this->postParam("last_name")) ? "" : $this->postParam("last_name"));
                } catch (InvalidUserNameException $ex) {
                    $this->flashFail("err", tr("error"), tr("invalid_real_name"));
                }

                $user->setPseudo(is_empty_str($this->postParam("pseudo")) ? null : $this->postParam("pseudo"));
                $user->setStatus(is_empty_str($this->postParam("status")) ? null : $this->postParam("status"));
                $user->setHometown(is_empty_str($this->postParam("hometown")) ? null : $this->postParam("hometown"));


                if (strtotime($this->postParam("birthday")) < time()) {
                    $user->setBirthday(empty($this->postParam("birthday")) ? null : strtotime($this->postParam("birthday")));
                }

                if ($this->postParam("birthday_privacy") <= 1 && $this->postParam("birthday_privacy") >= 0) {
                    $user->setBirthday_Privacy($this->postParam("birthday_privacy"));
                }

                if ($this->postParam("marialstatus") <= 8 && $this->postParam("marialstatus") >= 0) {
                    $maritalStatus = (int) $this->postParam("marialstatus");
                    $user->setMarital_Status($maritalStatus);

                    if (in_array($maritalStatus, [0, 1, 8], true)) {
                        $user->setMarital_Status_User(null);
                    } else {
                        $partnerAddress = trim((string) $this->postParam("maritalstatus-user"));
                        if (empty($partnerAddress)) {
                            $user->setMarital_Status_User(null);
                        } else {
                            $mUser = (new Users())->getByAddress($partnerAddress);
                            if ($mUser && $mUser->getId() !== $this->user->id) {
                                $user->setMarital_Status_User($mUser->getId());
                            }
                        }
                    }
                }

                if ($this->postParam("politViews") <= 9 && $this->postParam("politViews") >= 0) {
                    $user->setPolit_Views($this->postParam("politViews"));
                }

                if ($this->postParam("pronouns") <= 2 && $this->postParam("pronouns") >= 0) {
                    switch ($this->postParam("pronouns")) {
                        case '0':
                            $user->setSex(0);
                            break;
                        case '1':
                            $user->setSex(1);
                            break;
                        case '2':
                            $user->setSex(2);
                            break;
                    }
                }
                $user->setAudio_broadcast_enabled($this->checkbox("broadcast_music"));

                if (!empty($this->postParam("phone")) && $this->postParam("phone") !== $user->getPhone()) {
                    if (!OPENVK_ROOT_CONF["openvk"]["credentials"]["smsc"]["enable"]) {
                        $this->flashFail("err", tr("error_segmentation"), "котлетки");
                    }

                    $code = $user->setPhoneWithVerification($this->postParam("phone"));

                    if (!Sms::send($this->postParam("phone"), "OPENVK - Your verification code is: $code")) {
                        $this->flashFail("err", tr("error_segmentation"), "котлетки: Remote err!");
                    }
                }
            } elseif ($_GET['act'] === "contacts") {
                if (empty($this->postParam("email_contact")) || Validator::i()->emailValid($this->postParam("email_contact"))) {
                    $user->setEmail_Contact(empty($this->postParam("email_contact")) ? null : $this->postParam("email_contact"));
                } else {
                    $this->flashFail("err", tr("invalid_email_address"), tr("invalid_email_address_comment"));
                }

                $telegram = $this->postParam("telegram");
                if (empty($telegram) || Validator::i()->telegramValid($telegram)) {
                    if (strpos($telegram, "t.me/") === 0) {
                        $user->setTelegram(empty($telegram) ? null : substr($telegram, 5));
                    } else {
                        $user->setTelegram(empty($telegram) ? null : ltrim($telegram, "@"));
                    }
                } else {
                    $this->flashFail("err", tr("invalid_telegram_name"), tr("invalid_telegram_name_comment"));
                }

                $user->setCity(is_empty_str($this->postParam("city")) ? null : $this->postParam("city"));
                $user->setAddress(is_empty_str($this->postParam("address")) ? null : $this->postParam("address"));

                $website = $this->postParam("website") ?? "";
                if (is_empty_str($website)) {
                    $user->setWebsite(null);
                } else {
                    $user->setWebsite((!parse_url($website, PHP_URL_SCHEME) ? "https://" : "") . $website);
                }
            } elseif ($_GET['act'] === "interests") {
                $user->setInterests(is_empty_str($this->postParam("interests")) ? null : ovk_proc_strtr($this->postParam("interests"), 1000));
                $user->setFav_Music(is_empty_str($this->postParam("fav_music")) ? null : ovk_proc_strtr($this->postParam("fav_music"), 1000));
                $user->setFav_Films(is_empty_str($this->postParam("fav_films")) ? null : ovk_proc_strtr($this->postParam("fav_films"), 1000));
                $user->setFav_Shows(is_empty_str($this->postParam("fav_shows")) ? null : ovk_proc_strtr($this->postParam("fav_shows"), 1000));
                $user->setFav_Books(is_empty_str($this->postParam("fav_books")) ? null : ovk_proc_strtr($this->postParam("fav_books"), 1000));
                $user->setFav_Quote(is_empty_str($this->postParam("fav_quote")) ? null : ovk_proc_strtr($this->postParam("fav_quote"), 1000));
                $user->setFav_Games(is_empty_str($this->postParam("fav_games")) ? null : ovk_proc_strtr($this->postParam("fav_games"), 1000));
                $user->setAbout(is_empty_str($this->postParam("about")) ? null : ovk_proc_strtr($this->postParam("about"), 1000));
            } elseif ($_GET["act"] === "backdrop") {
                if ($this->postParam("subact") === "remove") {
                    $user->unsetBackDropPictures();
                    $user->save();
                    $this->flashFail("succ", tr("backdrop_succ_rem"), tr("backdrop_succ_desc")); # will exit
                }

                $pic1 = $pic2 = null;
                try {
                    if ($_FILES["backdrop1"]["error"] !== UPLOAD_ERR_NO_FILE) {
                        $pic1 = Photo::fastMake($user->getId(), "Profile backdrop (system)", $_FILES["backdrop1"]);
                    }

                    if ($_FILES["backdrop2"]["error"] !== UPLOAD_ERR_NO_FILE) {
                        $pic2 = Photo::fastMake($user->getId(), "Profile backdrop (system)", $_FILES["backdrop2"]);
                    }
                } catch (InvalidStateException $e) {
                    $this->flashFail("err", tr("backdrop_error_title"), tr("backdrop_error_no_media"));
                }

                if ($pic1 == $pic2 && is_null($pic1)) {
                    $this->flashFail("err", tr("backdrop_error_title"), tr("backdrop_error_no_media"));
                }

                $user->setBackDropPictures($pic1, $pic2);
                $user->save();
                $this->flashFail("succ", tr("backdrop_succ"), tr("backdrop_succ_desc"));
            } elseif ($_GET['act'] === "status") {
                if (mb_strlen($this->postParam("status")) > 255) {
                    $statusLength = (string) mb_strlen($this->postParam("status"));
                    $this->flashFail("err", tr("error"), tr("error_status_too_long", $statusLength), null, true);
                }

                $user->setStatus(is_empty_str($this->postParam("status")) ? null : $this->postParam("status"));
                $user->setAudio_broadcast_enabled($this->postParam("broadcast") == 1);
                $user->save();

                $this->returnJson([
                    "success" => true,
                ]);
            } elseif ($_GET['act'] === "additional") {
                $maxAddFields = ovkGetQuirk("users.max-fields");
                $items = [];

                for ($i = 0; $i < $maxAddFields; $i++) {
                    if (is_empty_str($this->postParam("name_" . $i))) {
                        continue;
                    }

                    $items[] = [
                        "name"  => $this->postParam("name_" . $i),
                        "text"  => $this->postParam("text_" . $i),
                        "place" => $this->postParam("place_" . $i),
                    ];
                }

                \openvk\Web\Models\Entities\UserInfoEntities\AdditionalField::resetByOwner($this->user->id);
                foreach ($items as $new_field_info) {
                    $name = ovk_proc_strtr($new_field_info["name"], 50);
                    $text = ovk_proc_strtr($new_field_info["text"], 1000);
                    if (ctype_space($name) || ctype_space($text)) {
                        continue;
                    }

                    $place = (int) ($new_field_info["place"]);

                    $new_field = new \openvk\Web\Models\Entities\UserInfoEntities\AdditionalField();
                    $new_field->setOwner($this->user->id);
                    $new_field->setName($name);
                    $new_field->setText($text);
                    $new_field->setPlace([0, 1][$place] ? $place : 0);

                    $new_field->save();
                }
            }

            try {
                if ($_GET['act'] !== "additional") {
                    $user->save();
                }
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $this->flashFail("err", tr("error"), tr("error_shorturl"));
                } else {
                    throw $ex;
                }
            }

            $this->flash("succ", tr("changes_saved"), tr("changes_saved_comment"));
        }

        $this->template->mode = in_array($this->queryParam("act"), [
            "main", "contacts", "interests", "avatar", "backdrop", "additional",
        ]) ? $this->queryParam("act")
            : "main";

        $this->template->user = $user;
    }

    public function renderVerifyPhone(): void
    {
        $this->assertUserLoggedIn();
        $this->willExecuteWriteAction();

        $user = $this->user->identity;
        if (!$user->hasPendingNumberChange()) {
            exit;
        } else {
            $this->template->change = $user->getPendingPhoneVerification();
        }

        if ($_SERVER["REQUEST_METHOD"] === "POST") {
            if (!$user->verifyNumber($this->postParam("code") ?? 0)) {
                $this->flashFail("err", tr("error"), tr("invalid_code"));
            }

            $this->flash("succ", tr("changes_saved"), tr("changes_saved_comment"));
        }
    }

    public function renderSub(): void
    {
        $this->assertUserLoggedIn();
        $this->willExecuteWriteAction();

        if ($_SERVER["REQUEST_METHOD"] !== "POST") {
            exit("Invalid state");
        }

        $user = $this->users->get((int) $this->postParam("id"));
        if (!$user) {
            exit("Invalid state");
        }

        $act = $this->postParam("act");
        if (!in_array($act, ["add", "rem", "rej"], true)) {
            $this->flashFail("err", tr("error"), tr("forbidden"));
        }

        $status = $user->getSubscriptionStatus($this->user->identity);

        if ($act === "add") {
            if (!$user->canReceiveFriendRequestsFrom($this->user->identity)) {
                $this->flashFail("err", tr("error"), tr("forbidden"));
            }

            if ($status === User::SUBSCRIPTION_ABSENT) {
                if (\openvk\Web\Util\EventRateLimiter::i()->tryToLimit($this->user->identity, "friends.outgoing_sub")) {
                    $this->flashFail("err", tr("error"), tr("limit_exceed_exception"));
                }

                $user->toggleSubscription($this->user->identity);
            } elseif ($status === User::SUBSCRIPTION_INCOMING) {
                $user->toggleSubscription($this->user->identity);
            }
        } elseif ($act === "rem") {
            if ($status === User::SUBSCRIPTION_OUTGOING || $status === User::SUBSCRIPTION_MUTUAL) {
                $user->toggleSubscription($this->user->identity);
            }
        } elseif ($act === "rej") {
            if ($status === User::SUBSCRIPTION_INCOMING) {
                $user->changeFlags($this->user->identity, 0b10000000, true);
            }
        }

        $this->redirect($_SERVER['HTTP_REFERER']);
    }

    public function renderSetAvatar()
    {
        $this->assertUserLoggedIn();
        $this->willExecuteWriteAction();

        $photo = new Photo();
        try {
            $photo->setOwner($this->user->id);
            $photo->setDescription("Profile image");
            $photo->setFile($_FILES["blob"]);
            $photo->setCreated(time());
            $photo->save();
        } catch (\Throwable $ex) {
            $this->flashFail("err", tr("error"), tr("error_upload_failed"), null, (int) $this->postParam("ajax", true) == 1);
        }

        $album = (new Albums())->getUserAvatarAlbum($this->user->identity);
        $album->addPhoto($photo);
        $album->setEdited(time());
        $album->save();

        $flags = 0;
        $flags |= 0b00010000;

        if ($this->postParam("on_wall") == 1) {
            $post = new Post();
            $post->setOwner($this->user->id);
            $post->setWall($this->user->id);
            $post->setCreated(time());
            $post->setContent("");
            $post->setFlags($flags);
            $post->save();

            $post->attach($photo);
        }

        if ((int) $this->postParam("ajax", true) == 1) {
            $this->returnJson([
                "success"   => true,
                "new_photo" => $photo->getPrettyId(),
                "url"       => $photo->getURL(),
            ]);
        } else {
            $this->flashFail("succ", tr("photo_saved"), tr("photo_saved_comment"));
        }
    }

    public function renderDeleteAvatar()
    {
        $this->assertUserLoggedIn();
        $this->assertNoCSRF();
        $this->willExecuteWriteAction();

        $avatar = $this->user->identity->getAvatarPhoto();

        if (!$avatar) {
            $this->flashFail("succ", tr("error"), "no avatar bro", null, true);
        }

        $avatar->isolate();

        $newAvatar = $this->user->identity->getAvatarPhoto();

        if (!$newAvatar) {
            $this->returnJson([
                "success" => true,
                "has_new_photo" => false,
                "new_photo" => null,
                "url"       => "/assets/packages/static/openvk/img/camera_200.png",
            ]);
        } else {
            $this->returnJson([
                "success" => true,
                "has_new_photo" => true,
                "new_photo" => $newAvatar->getPrettyId(),
                "url"       => $newAvatar->getURL(),
            ]);
        }
    }

    public function renderSettings(): void
    {
        $this->assertUserLoggedIn();

        $id = $this->user->id; #TODO: when ACL'll be done, allow admins to edit users via ?GUID=(chandler guid)

        if (!$id) {
            $this->notFound();
        }

        if (in_array($this->queryParam("act"), ["finance", "finance.top-up"]) && !OPENVK_ROOT_CONF["openvk"]["preferences"]["commerce"]) {
            $this->flashFail("err", tr("error"), tr("feature_disabled"));
        }

        $user = $this->users->get($id);
        if ($_SERVER["REQUEST_METHOD"] === "POST") {
            $this->willExecuteWriteAction();

            if ($_GET['act'] === "main" || $_GET['act'] == null) {
                if ($this->postParam("old_pass") && $this->postParam("new_pass") && $this->postParam("repeat_pass")) {
                    if ($this->postParam("new_pass") === $this->postParam("repeat_pass")) {
                        if ($this->user->identity->is2faEnabled()) {
                            $code = $this->postParam("password_change_code");
                            if (!($code === (new Totp())->GenerateToken(Base32::decode($this->user->identity->get2faSecret())) || $this->user->identity->use2faBackupCode((int) $code))) {
                                $this->flashFail("err", tr("error"), tr("incorrect_2fa_code"));
                            }
                        }

                        if (!$this->user->identity->getChandlerUser()->updatePassword($this->postParam("new_pass"), $this->postParam("old_pass"))) {
                            $this->flashFail("err", tr("error"), tr("error_old_password"));
                        }
                    } else {
                        $this->flashFail("err", tr("error"), tr("error_new_password"));
                    }
                }

                if ($this->postParam("new_email")) {
                    if (!Validator::i()->emailValid($this->postParam("new_email"))) {
                        $this->flashFail("err", tr("invalid_email_address"), tr("invalid_email_address_comment"));
                    }

                    if (!Authenticator::verifyHash($this->postParam("email_change_pass"), $user->getChandlerUser()->getRaw()->passwordHash)) {
                        $this->flashFail("err", tr("error"), tr("incorrect_password"));
                    }

                    if ($user->is2faEnabled()) {
                        $code = $this->postParam("email_change_code");
                        if (!($code === (new Totp())->GenerateToken(Base32::decode($user->get2faSecret())) || $user->use2faBackupCode((int) $code))) {
                            $this->flashFail("err", tr("error"), tr("incorrect_2fa_code"));
                        }
                    }

                    if ($this->postParam("new_email") !== $user->getEmail()) {
                        if (OPENVK_ROOT_CONF['openvk']['preferences']['security']['requireEmail']) {
                            $request = (new EmailChangeVerifications())->getLatestByUser($user);
                            if (!is_null($request) && $request->isNew()) {
                                $this->flashFail("err", tr("forbidden"), tr("email_rate_limit_error"));
                            }

                            $verification = new EmailChangeVerification();
                            $verification->setProfile($user->getId());
                            $verification->setNew_Email($this->postParam("new_email"));
                            $verification->save();

                            $params = [
                                "key"   => $verification->getKey(),
                                "name"  => $user->getCanonicalName(),
                            ];
                            $this->sendmail($this->postParam("new_email"), "change-email", $params); #Vulnerability possible
                            $this->flashFail("succ", tr("information_-1"), tr("email_change_confirm_message"));
                        }

                        try {
                            $user->changeEmail($this->postParam("new_email"));
                        } catch (UniqueConstraintViolationException $ex) {
                            $this->flashFail("err", tr("error"), tr("user_already_exists"));
                        }
                    }
                }

                if (!$user->setShortCode(empty($this->postParam("sc")) ? null : $this->postParam("sc"))) {
                    $this->flashFail("err", tr("error"), tr("error_shorturl_incorrect"));
                }
            } elseif ($_GET['act'] === "privacy") {
                $settings = PrivacySettings::getPossibleSettings();
                foreach ($settings as $setting) {
                    $input = $this->postParam(str_replace(".", "_", $setting));
                    if (!is_null($input)) {
                        $user->setPrivacySetting($setting, min(3, abs((int) $input)));
                    }
                }

                $prof = $this->postParam("profile_type") == 1 || $this->postParam("profile_type") == 0 ? (int) $this->postParam("profile_type") : 0;
                $user->setProfile_type($prof);

            } elseif ($_GET['act'] === "finance.top-up") {
                $token   = $this->postParam("key0") . $this->postParam("key1") . $this->postParam("key2") . $this->postParam("key3");
                $voucher = (new Vouchers())->getByToken($token);
                if (!$voucher) {
                    $this->flashFail("err", tr("invalid_voucher"), tr("voucher_bad"));
                }

                $perm = $voucher->willUse($user);
                if (!$perm) {
                    $this->flashFail("err", tr("invalid_voucher"), tr("voucher_bad"));
                }

                $user->setCoins($user->getCoins() + $voucher->getCoins());
                $user->setRating($user->getRating() + $voucher->getRating());
                $user->save();

                $this->flashFail("succ", tr("voucher_good"), tr("voucher_redeemed"));
            } elseif ($_GET['act'] === "interface") {
                if (!is_null(Themepacks::i()[$this->postParam("style")]) || $this->postParam("style") === Themepacks::DEFAULT_THEME_ID) {
                    if ($this->postParam("theme_for_session") != "1") {
                        $user->setStyle($this->postParam("style"));
                    }
                    $this->setSessionTheme($this->postParam("style"));
                }

                if ($this->postParam("style_avatar") <= 2 && $this->postParam("style_avatar") >= 0) {
                    $user->setStyle_Avatar((int) $this->postParam("style_avatar"));
                }

                if (in_array($this->postParam("rating"), [0, 1])) {
                    $user->setShow_Rating((int) $this->postParam("rating"));
                }

                if (in_array($this->postParam("microblog"), [0, 1])) {
                    $user->setMicroblog((int) $this->postParam("microblog"));
                }

                if (in_array($this->postParam("nsfw"), [0, 1, 2])) {
                    $user->setNsfwTolerance((int) $this->postParam("nsfw"));
                }

                if (in_array($this->postParam("main_page"), [0, 1])) {
                    $user->setMain_Page((int) $this->postParam("main_page"));
                }
            } elseif ($_GET['act'] === "lMenu") {
                $settings = [
                    "menu_bildoj"    => "photos",
                    "menu_muziko"    => "audios",
                    "menu_filmetoj"  => "videos",
                    "menu_mesagoj"   => "messages",
                    "menu_notatoj"   => "notes",
                    "menu_grupoj"    => "groups",
                    "menu_eventoj"   => "events",
                    "menu_novajoj"   => "news",
                    "menu_ligiloj"   => "links",
                    "menu_standardo" => "poster",
                    "menu_aplikoj"   => "apps",
                    "menu_doxc"      => "docs",
                    "menu_feva"      => "fave",
                    "menu_stickers"  => "stickers",
                ];
                foreach ($settings as $checkbox => $setting) {
                    $user->setLeftMenuItemStatus($setting, $this->checkbox($checkbox));
                }
            }

            try {
                $user->save();
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $this->flashFail("err", tr("error"), tr("error_shorturl"));
                } else {
                    throw $ex;
                }
            }

            $this->flash("succ", tr("changes_saved"), tr("changes_saved_comment"));
        }
        $this->template->mode = in_array($this->queryParam("act"), [
            "main", "security", "privacy", "finance", "finance.top-up", "interface", "blacklist",
        ]) ? $this->queryParam("act")
            : "main";

        if ($this->template->mode == "finance") {
            $address = OPENVK_ROOT_CONF["openvk"]["preferences"]["ton"]["address"];
            $text    = str_replace("$1", (string) $this->user->identity->getId(), OPENVK_ROOT_CONF["openvk"]["preferences"]["ton"]["hint"]);
            $qrCode  = explode("base64,", (new QRCode(new QROptions([
                "imageTransparent" => false,
            ])))->render("ton://transfer/$address?text=$text"));

            $this->template->qrCodeType = substr($qrCode[0], 5);
            $this->template->qrCodeData = $qrCode[1];
        } elseif ($this->template->mode === "blacklist") {
            $page   = (int) ($this->queryParam('p') ?? 1);
            $count  = 10;
            $offset = ($page - 1) * $count;

            $this->template->blSize  = $this->user->identity->getBlacklistSize();
            $this->template->blItems = $this->user->identity->getBlacklist($offset, $count);
            $this->template->paginatorConf = (object) [
                "count"   => $this->template->blSize,
                "page"    => $page,
                "amount"  => sizeof($this->template->blItems),
                "perPage" => OPENVK_DEFAULT_PER_PAGE,
                "tidy"    => false,
                "atTop"   => false,
            ];
        }

        $this->template->user   = $user;
        $this->template->themes = Themepacks::i()->getThemeListOrdered();
    }

    public function renderDeactivate(): void
    {
        $this->assertUserLoggedIn();
        $this->willExecuteWriteAction();

        $flags = 0;
        $reason = $this->postParam("deactivate_reason");
        $share = $this->postParam("deactivate_share");

        if ($share) {
            $flags |= 0b00100000;

            $post = new Post();
            $post->setOwner($this->user->id);
            $post->setWall($this->user->id);
            $post->setCreated(time());
            $post->setContent($reason);
            $post->setFlags($flags);
            $post->save();
        }

        $this->user->identity->deactivate($reason);

        $this->redirect("/");
    }

    public function renderTwoFactorAuthSettings(): void
    {
        $this->assertUserLoggedIn();

        if ($this->user->identity->is2faEnabled()) {
            if ($_SERVER["REQUEST_METHOD"] === "POST") {
                if (!Authenticator::verifyHash($this->postParam("password"), $this->user->identity->getChandlerUser()->getRaw()->passwordHash)) {
                    $this->flashFail("err", tr("error"), tr("incorrect_password"));
                }

                $this->user->identity->generate2faBackupCodes();
                $this->template->_template = "User/TwoFactorAuthCodes.latte";
                $this->template->codes = $this->user->identity->get2faBackupCodes();
                return;
            }

            $this->redirect("/settings");
        }

        $secret = Base32::encode(Totp::GenerateSecret(16));
        if ($_SERVER["REQUEST_METHOD"] === "POST") {
            $this->willExecuteWriteAction();

            if (!Authenticator::verifyHash($this->postParam("password"), $this->user->identity->getChandlerUser()->getRaw()->passwordHash)) {
                $this->flashFail("err", tr("error"), tr("incorrect_password"));
            }

            $secret = $this->postParam("secret");
            $code   = $this->postParam("code");

            if ($code === (new Totp())->GenerateToken(Base32::decode($secret))) {
                $this->user->identity->set2fa_secret($secret);
                $this->user->identity->save();

                $this->flash("succ", tr("two_factor_authentication_enabled_message"), tr("two_factor_authentication_enabled_message_description"));
                $this->redirect("/settings");
            }

            $this->template->secret = $secret;
            $this->flash("err", tr("error"), tr("incorrect_code"));
        } else {
            $this->template->secret = $secret;
        }

        # Why are these crutch? For some reason, the QR code is not displayed if you just pass the render output to the view

        $issuer = OPENVK_ROOT_CONF["openvk"]["appearance"]["name"];
        $email  = $this->user->identity->getEmail();
        $qrCode = explode("base64,", (new QRCode(new QROptions([
            "imageTransparent" => false,
        ])))->render("otpauth://totp/$issuer:$email?secret=$secret&issuer=$issuer"));

        $this->template->qrCodeType = substr($qrCode[0], 5);
        $this->template->qrCodeData = $qrCode[1];
    }

    public function renderDisableTwoFactorAuth(): void
    {
        $this->assertUserLoggedIn();
        $this->willExecuteWriteAction();

        if (!Authenticator::verifyHash($this->postParam("password"), $this->user->identity->getChandlerUser()->getRaw()->passwordHash)) {
            $this->flashFail("err", tr("error"), tr("incorrect_password"));
        }

        $this->user->identity->set2fa_secret(null);
        $this->user->identity->save();
        $this->flashFail("succ", tr("information_-1"), tr("two_factor_authentication_disabled_message"));
    }

    public function renderResetThemepack(): void
    {
        $this->setSessionTheme(Themepacks::DEFAULT_THEME_ID);

        if ($this->user) {
            $this->willExecuteWriteAction();

            $this->user->identity->setStyle(Themepacks::DEFAULT_THEME_ID);
            $this->user->identity->save();
        }

        $this->redirect("/");
    }

    public function renderCoinsTransfer(): void
    {
        $this->assertUserLoggedIn();
        $this->willExecuteWriteAction();

        if (!OPENVK_ROOT_CONF["openvk"]["preferences"]["commerce"]) {
            $this->flashFail("err", tr("error"), tr("feature_disabled"));
        }

        $receiverAddress = $this->postParam("receiver");
        $value           = (int) $this->postParam("value");
        $message         = $this->postParam("message");

        if (!$receiverAddress || !$value) {
            $this->flashFail("err", tr("failed_to_tranfer_points"), tr("not_all_information_has_been_entered"));
        }

        if ($value < 0) {
            $this->flashFail("err", tr("failed_to_tranfer_points"), tr("negative_transfer_value"));
        }

        if (iconv_strlen($message) > 255) {
            $this->flashFail("err", tr("failed_to_tranfer_points"), tr("message_is_too_long"));
        }

        $receiver = $this->users->getByAddress($receiverAddress);
        if (!$receiver || $receiver->isReadOnlyFor($this->user->identity) || !$receiver->canBeViewedBy($this->user->identity)) {
            $this->flashFail("err", tr("failed_to_tranfer_points"), tr("receiver_not_found"));
        }

        if ($this->user->identity->getCoins() < $value) {
            $this->flashFail("err", tr("failed_to_tranfer_points"), tr("you_dont_have_enough_points"));
        }

        if ($this->user->id !== $receiver->getId()) {
            $this->user->identity->setCoins($this->user->identity->getCoins() - $value);
            $this->user->identity->save();

            $receiver->setCoins($receiver->getCoins() + $value);
            $receiver->save();

            (new CoinsTransferNotification($receiver, $this->user->identity, $value, $message))->emit();
        }

        $this->flashFail("succ", tr("information_-1"), tr("points_transfer_successful", tr("points_amount", $value), $receiver->getURL(), htmlentities($receiver->getCanonicalName())));
    }

    public function renderIncreaseRating(): void
    {
        $this->assertUserLoggedIn();
        $this->willExecuteWriteAction();

        if (!OPENVK_ROOT_CONF["openvk"]["preferences"]["commerce"]) {
            $this->flashFail("err", tr("error"), tr("feature_disabled"));
        }

        $receiverAddress = $this->postParam("receiver");
        $value           = (int) $this->postParam("value");
        $message         = $this->postParam("message");

        if (!$receiverAddress || !$value) {
            $this->flashFail("err", tr("failed_to_increase_rating"), tr("not_all_information_has_been_entered"));
        }

        if ($value < 0) {
            $this->flashFail("err", tr("failed_to_increase_rating"), tr("negative_rating_value"));
        }

        if (iconv_strlen($message) > 255) {
            $this->flashFail("err", tr("failed_to_increase_rating"), tr("message_is_too_long"));
        }

        $receiver = $this->users->getByAddress($receiverAddress);
        if (!$receiver || $receiver->isReadOnlyFor($this->user->identity)) {
            $this->flashFail("err", tr("failed_to_increase_rating"), tr("receiver_not_found"));
        }

        if ($this->user->identity->getCoins() < $value) {
            $this->flashFail("err", tr("failed_to_increase_rating"), tr("you_dont_have_enough_points"));
        }

        $this->user->identity->setCoins($this->user->identity->getCoins() - $value);
        $this->user->identity->save();

        $receiver->setRating($receiver->getRating() + $value);
        $receiver->save();

        if ($this->user->id !== $receiver->getId() && $receiver->canBeViewedBy($this->user->identity)) {
            (new RatingUpNotification($receiver, $this->user->identity, $value, $message))->emit();
        }

        $this->flashFail("succ", tr("information_-1"), tr("rating_increase_successful", $receiver->getURL(), htmlentities($receiver->getCanonicalName()), $value));
    }

    public function renderEmailChangeFinish(): void
    {
        $request = (new EmailChangeVerifications())->getByToken(str_replace(" ", "+", $this->queryParam("key")));
        if (!$request || !$request->isStillValid()) {
            $this->flash("err", tr("token_manipulation_error"), tr("token_manipulation_error_comment"));
            $this->redirect("/settings");
        } else {
            $request->delete(false);

            try {
                $request->getUser()->changeEmail($request->getNewEmail());
            } catch (UniqueConstraintViolationException $ex) {
                $this->flashFail("err", tr("error"), tr("user_already_exists"));
            }

            $this->flash("succ", tr("changes_saved"), tr("changes_saved_comment"));
            $this->redirect("/settings");
        }
    }

    public function renderFave(): void
    {
        $this->assertUserLoggedIn();

        $page    = (int) ($this->queryParam("p") ?? 1);
        $section = $this->queryParam("section") ?? "posts";
        $display_section = "posts";
        $data    = null;
        $count   = 0;

        switch ($section) {
            default:
                $this->notFound();
                break;
            case 'wall':
            case 'post':
            case 'posts':
                $data = (new Faves())->fetchLikesSection($this->user->identity, 'Post', $page);
                $count = (new Faves())->fetchLikesSectionCount($this->user->identity, 'Post');
                $display_section = "posts";
                break;
            case 'comment':
            case 'comments':
                $data = (new Faves())->fetchLikesSection($this->user->identity, 'Comment', $page);
                $count = (new Faves())->fetchLikesSectionCount($this->user->identity, 'Comment');
                $display_section = "comments";
                break;
            case 'photo':
            case 'photos':
                $data = (new Faves())->fetchLikesSection($this->user->identity, 'Photo', $page);
                $count = (new Faves())->fetchLikesSectionCount($this->user->identity, 'Photo');
                $display_section = "photos";
                break;
            case 'video':
            case 'videos':
                $data = (new Faves())->fetchLikesSection($this->user->identity, 'Video', $page);
                $count = (new Faves())->fetchLikesSectionCount($this->user->identity, 'Video');
                $display_section = "videos";
                break;
            case 'note':
            case 'notes':
                $data = (new Faves())->fetchLikesSection($this->user->identity, 'Note', $page);
                $count = (new Faves())->fetchLikesSectionCount($this->user->identity, 'Note');
                $display_section = "notes";
                break;
        }

        $this->template->data = iterator_to_array($data);
        $this->template->count = $count;
        $this->template->page  = $page;
        $this->template->perPage = OPENVK_DEFAULT_PER_PAGE;
        $this->template->section = $display_section;

        $this->template->paginatorConf = (object) [
            "page"      => $page,
            "count"     => $count,
            "amount"    => sizeof($this->template->data),
            "perPage"   => $this->template->perPage,
            "atBottom"  => false,
            "atTop"     => false,
            "tidy"      => true,
            'pageCount' => ceil($count / $this->template->perPage),
        ];
        $this->template->extendedPaginatorConf = clone $this->template->paginatorConf;
        $this->template->extendedPaginatorConf->space = 11;
        $this->template->paginatorConf->atTop = true;
    }
}
