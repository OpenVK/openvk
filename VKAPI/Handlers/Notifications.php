<?php

declare(strict_types=1);

namespace openvk\VKAPI\Handlers;

use openvk\Web\Models\Entities\Club;
use openvk\Web\Models\Entities\Comment;
use openvk\Web\Models\Repositories\{Notifications as Notifs, Clubs, Users};
use openvk\Web\Util\NotificationBroker;

final class Notifications extends VKAPIRequestHandler
{
    public function get(
        int $count = 10,
        string $from = "",
        int $offset = 0,
        string $start_from = "",
        string $filters = "",
        int $start_time = 0,
        int $end_time = 0,
        int $archived = 1
    ) {
        $this->requireUser();

        $res = (object) [
            "items"       => [],
            "profiles"    => [],
            "groups"      => [],
            "last_viewed" => $this->getUser()->getNotificationOffset(),
        ];

        if ($count > 100) {
            $this->fail(125, "Count is too big");
        }

        if (!eventdb()) {
            return $res;
        }

        $notifs = array_slice(iterator_to_array((new Notifs())->getNotificationsByUser($this->getUser(), $this->getUser()->getNotificationOffset(), (bool) $archived, 1, $offset + $count)), $offset);
        $tmpProfiles = [];
        foreach ($notifs as $notif) {
            $sxModel = $notif->getModel(1);

            if (!method_exists($sxModel, "getAvatarUrl")) {
                $sxModel = $notif->getModel(0);
            }

            if ($sxModel instanceof Comment) {
                $sxModel = $sxModel->getOwner();
            }

            $tmpProfiles[] = $sxModel instanceof Club ? $sxModel->getId() * -1 : $sxModel->getId();
            $res->items[] = $notif->toVkApiStruct();
        }

        foreach (array_unique($tmpProfiles) as $id) {
            if ($id > 0) {
                $sxModel = (new Users())->get($id);
                if (!$sxModel) {
                    continue;
                }
                $isDeleted = $sxModel->isDeleted();
                $result  = (object) [
                    "id"               => $sxModel->getId(),
                    "uid"              => $sxModel->getId(),
                    "first_name"       => $isDeleted ? "DELETED" : $sxModel->getFirstName(),
                    "last_name"        => $isDeleted ? "" : $sxModel->getLastName(),
                    "sex"              => $sxModel->isFemale() ? 1 : ($sxModel->isNeutral() ? 0 : 2),
                    "photo"            => $sxModel->getAvatarUrl(),
                    "photo_rec"        => $sxModel->getAvatarUrl(),
                    "photo_medium_rec" => $sxModel->getAvatarUrl("tiny"),
                    "photo_50"         => $sxModel->getAvatarUrl("tiny"),
                    "photo_100"        => $sxModel->getAvatarUrl("normal"),
                    "screen_name"      => $sxModel->getURL(true),
                ];

                $res->profiles[] = $result;
            } else {
                $sxModel = (new Clubs())->get(abs($id));
                if (!$sxModel) {
                    continue;
                }
                $result  = $sxModel->toVkApiStruct($this->getUser());
                $result->gid          = $sxModel->getId();
                $result->photo        = $sxModel->getAvatarUrl('miniscule');
                $result->photo_medium = $sxModel->getAvatarUrl('tiny');

                $res->groups[] = $result;
            }
        }

        return $res;
    }

    public function markAsViewed()
    {
        $this->requireUser();
        $this->willExecuteWriteAction();

        try {
            $this->getUser()->updateNotificationOffset();
            $this->getUser()->save();
        } catch (\Throwable $e) {
            return 0;
        }

        return 1;
    }

    public function fetch(string $last_id = "0")
    {
        $this->requireUser();
        $userId = $this->getUser()->getId();

        $res = (object) [
            "items"    => [],
            "profiles" => [],
            "groups"   => [],
            "next_last_id" => $last_id,
        ];

        try {
            $broker = NotificationBroker::i();
            $events = $broker->getNew($userId, $last_id);

            if (empty($events)) {
                return $res;
            }

            $tmpProfiles = [];
            $tmpGroups   = [];

            foreach ($events as $event) {
                $currentId = $event['id'];
                $rawPayload = $event['data'];

                $notification = (new Notifs())->fromArray($rawPayload);

                if (!$notification) {
                    continue;
                }

                $res->items[] = $notification->toVkApiStruct();
                $res->new_lastId = $currentId;

                $sxModel = $notification->getModel(1);
                if (!method_exists($sxModel, "getAvatarUrl")) {
                    $sxModel = $notification->getModel(0);
                }

                if ($sxModel instanceof Club) {
                    $tmpGroups[] = $sxModel;
                } elseif ($sxModel instanceof Users) {
                    $tmpProfiles[] = $sxModel;
                }
            }

            foreach (array_unique($tmpProfiles, SORT_REGULAR) as $user) {
                if (!$user) {
                    continue;
                }
                $isDeleted = $user->isDeleted();
                $res->profiles[] = (object) [
                    "id"               => $user->getId(),
                    "uid"              => $user->getId(),
                    "first_name"       => $isDeleted ? "DELETED" : $user->getFirstName(),
                    "last_name"        => $isDeleted ? "" : $user->getLastName(),
                    "sex"              => $user->isFemale() ? 1 : ($user->isNeutral() ? 0 : 2),
                    "photo"            => $user->getAvatarUrl(),
                    "photo_rec"        => $user->getAvatarUrl(),
                    "photo_medium_rec" => $user->getAvatarUrl("tiny"),
                    "photo_50"         => $user->getAvatarUrl("tiny"),
                    "photo_100"        => $user->getAvatarUrl("normal"),
                    "screen_name"      => $user->getShortCode(),
                ];
            }

            foreach (array_unique($tmpGroups, SORT_REGULAR) as $club) {
                if (!$club) {
                    continue;
                }
                $groupStruct = $club->toVkApiStruct($this->getUser());
                $groupStruct->gid          = $club->getId();
                $groupStruct->photo        = $club->getAvatarUrl('miniscule');
                $groupStruct->photo_medium = $club->getAvatarUrl('tiny');
                $res->groups[] = $groupStruct;
            }

            return $res;

        } catch (\Exception $e) {
            $this->fail(1981, "Internal error during event processing");
        }
    }

    public function getSettings(string $device_id = "", string $from = "", string $lang = ""): object
    {
        $this->requireUser();

        return (object) [
            "apps"     => [],
            "groups"   => [],
            "photos"   => [],
            "profiles" => [],
            "items"    => (object) [],
        ];
    }

    public function getIgnoredSources(int $offset = 0, int $count = 0, string $fields = ""): object
    {
        $this->requireUser();

        return (object) ["count" => 0, "items" => []];
    }
}
