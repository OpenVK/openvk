<?php

declare(strict_types=1);

namespace openvk\VKAPI\Handlers;

use openvk\Web\Models\Repositories\Comments as CommentsRepo;
use Chandler\Database\DatabaseConnection;
use openvk\Web\Models\Repositories\Posts as PostsRepo;
use openvk\Web\Models\Repositories\Photos as PhotosRepo;
use openvk\Web\Models\Repositories\Videos as VideosRepo;
use openvk\Web\Models\Repositories\Users as UsersRepo;
use openvk\Web\Models\Repositories\Clubs as ClubsRepo;
use openvk\Web\Models\Entities\User;
use openvk\Web\Models\Search\Feed;
use openvk\Web\Models\Search\CustomFeeds;
use openvk\VKAPI\Handlers\Wall;

final class Newsfeed extends VKAPIRequestHandler
{
    private function parseCursor(?string $start_from): array
    {
        if (!empty($start_from) && strpos($start_from, '_') !== false) {
            $parts = explode('_', $start_from);
            return [(int) $parts[0], (int) $parts[1]];
        }

        return [PHP_INT_MAX, PHP_INT_MAX];
    }

    public function get(string $fields = "", string $start_from = "", int $start_time = 0, int $end_time = 0, int $offset = 0, int $count = 30, int $extended = 1, int $forGodSakePleaseDoNotReportAboutMyOnlineActivity = 0, int $with_alien_wall_posts = 0, string $filters = 'post', int $return_banned = 0, int $return_nsfw = 0, ?int $list_id = null)
    {
        $this->requireUser();

        if ($forGodSakePleaseDoNotReportAboutMyOnlineActivity == 0 || VKAPI_DECL_VER_MAJOR <= 5 && VKAPI_DECL_VER_MINOR <= 63) {
            $this->getUser()->updOnline($this->getPlatform());
        }

        $count  = max(1, min(100, $count));
        $offset = max(0, min(1000, $offset));

        [$cursorTime, $cursorId] = $this->parseCursor($start_from);

        $feed = new Feed($this->getUser(), false, null);
        $list = null;

        if ($list_id) {
            $list = CustomFeeds::getById($list_id);

            if (!$list || $list->isDeleted() || !$list->isCustomFeed() || !$list->canBeViewedBy($this->getUser())) {
                $this->fail(15, "Access denied");
            }
        }

        $filters   = array_unique(explode(',', $filters));
        $fetchCap  = $offset + $count;
        $startTime = empty($start_time) ? 0 : $start_time;
        $endTime   = empty($end_time) ? PHP_INT_MAX : $end_time;

        # cheap rows only — full structs are hydrated after paging, not before
        $candidates = [];

        if (in_array('post', $filters)) {
            $posts = $feed->fetchFeed($return_banned != 0, $with_alien_wall_posts != 0, $return_nsfw === 0, "post", null, $list);
            $posts = $posts
                    ->where("created < ? OR (created = ? AND id < ?)", $cursorTime, $cursorTime, $cursorId)
                    ->where("? <= created", $startTime)
                    ->where("? >= created", $endTime);

            foreach ($posts->limit($fetchCap) as $post) {
                $entity = (new PostsRepo())->get($post->id);
                if (!$entity || \openvk\Web\Util\GeoBlock::i()->isBlocked($entity)) {
                    continue;
                }

                $candidates[] = ['type' => 'post', 'id' => $post->id, 'created' => $post->created];
            }
        }

        if (in_array('photo', $filters)) {
            # deeper cap: grouping below can collapse many rows into one item
            $photoFetchCap = min(500, $fetchCap * 5);

            $photos = $feed->fetchFeed($return_banned != 0, $with_alien_wall_posts != 0, $return_nsfw === 0, "photo", null, $list);
            $photos = $photos
                    ->where("created < ? OR (created = ? AND id < ?)", $cursorTime, $cursorTime, $cursorId)
                    ->where("? <= created", $startTime)
                    ->where("? >= created", $endTime)
                    ->where("EXISTS (SELECT 1 FROM `album_relations` `ar` INNER JOIN `albums` `al` ON `al`.`id` = `ar`.`collection` WHERE `ar`.`media` = `photos`.`id` AND `al`.`special_type` = 0)");

            # grouped by (source, UTC day): flat items don't render in real VK
            # clients (Kate Mobile confirmed) — they require photos:{count,items}.
            # groups only see this page's fetched rows, so a burst spanning a page
            # boundary can split into two groups — traded off against a full
            # server-side aggregate query.
            $photoGroups = [];
            $groupOrder  = [];
            foreach ($photos->limit($photoFetchCap) as $photo) {
                $photoEntity = (new PhotosRepo())->get($photo->id);
                if (!$photoEntity || \openvk\Web\Util\GeoBlock::i()->isBlocked($photoEntity)) {
                    continue;
                }

                $owner = (int) $photo->owner;
                $day   = intdiv((int) $photo->created, 86400);
                $key   = "{$owner}_{$day}";

                if (!isset($photoGroups[$key])) {
                    $photoGroups[$key] = [
                        'type'          => 'photo',
                        'owner'         => $owner,
                        'created'       => $photo->created,
                        'id'            => $photo->id,
                        'cursorCreated' => $photo->created,
                        'cursorId'      => $photo->id,
                        'memberIds'     => [],
                    ];
                    $groupOrder[] = $key;
                }

                $photoGroups[$key]['memberIds'][]     = $photo->id;
                $photoGroups[$key]['cursorCreated']   = $photo->created;
                $photoGroups[$key]['cursorId']        = $photo->id;
            }

            foreach ($groupOrder as $key) {
                $candidates[] = $photoGroups[$key];
            }
        }

        if (in_array('video', $filters)) {
            $videos = $feed->fetchFeed($return_banned != 0, $with_alien_wall_posts != 0, $return_nsfw === 0, "video", null, $list);
            $videos = $videos
                    ->where("created < ? OR (created = ? AND id < ?)", $cursorTime, $cursorTime, $cursorId)
                    ->where("? <= created", $startTime)
                    ->where("? >= created", $endTime);

            foreach ($videos->limit($fetchCap) as $video) {
                $videoEntity = (new VideosRepo())->get($video->id);
                if (!$videoEntity || \openvk\Web\Util\GeoBlock::i()->isBlocked($videoEntity)) {
                    continue;
                }

                $candidates[] = ['type' => 'video', 'id' => $video->id, 'created' => $video->created, 'owner' => (int) $video->owner];
            }
        }

        usort($candidates, function ($a, $b) {
            if ($a['created'] !== $b['created']) {
                return $b['created'] <=> $a['created'];
            }

            return $b['id'] <=> $a['id'];
        });

        $page = array_slice($candidates, $offset, $count);

        $next_from = null;
        if (!empty($page)) {
            $lastTuple = end($page);
            # anchor to the group's oldest member, not its display date, or the
            # next page re-fetches/re-groups it
            $cursorCreated = $lastTuple['cursorCreated'] ?? $lastTuple['created'];
            $cursorId      = $lastTuple['cursorId'] ?? $lastTuple['id'];
            $next_from     = "{$cursorCreated}_{$cursorId}";
        }

        $final_profiles = [];
        $final_groups   = [];

        # one at a time — a dropped post would desync a bulk call from the merged page order
        $hydratedPosts = [];
        foreach ($page as $tuple) {
            if ($tuple['type'] !== 'post') {
                continue;
            }

            $post = (new PostsRepo())->get($tuple['id']);
            if (!$post) {
                continue;
            }

            $response = (new Wall())->getById($post->getPrettyId(), $extended, $fields, $this->getUser());
            $items    = is_object($response) && isset($response->items) ? $response->items : (is_array($response) ? $response : []);
            if (empty($items)) {
                continue;
            }

            $item = $items[0];
            $item->type      = "post";
            $item->source_id = $item->owner_id;
            $hydratedPosts[$tuple['id']] = $item;

            if ($extended && is_object($response)) {
                foreach ($response->profiles ?? [] as $profile) {
                    $final_profiles[$profile->id] = $profile;
                }
                foreach ($response->groups ?? [] as $group) {
                    $final_groups[$group->id] = $group;
                }
            }
        }

        # wrapped shape required by real clients — see grouping note above
        $hydratedPhotos = [];
        $mediaOwnerIds  = [];
        foreach ($page as $tuple) {
            if ($tuple['type'] !== 'photo') {
                continue;
            }

            $visibleMembers = [];
            foreach ($tuple['memberIds'] as $memberId) {
                $photo = (new PhotosRepo())->get($memberId);
                if (!$photo || $photo->isDeleted() || !$photo->canBeViewedBy($this->getUser())) {
                    continue;
                }

                $visibleMembers[] = $photo;
            }

            if (empty($visibleMembers)) {
                continue;
            }

            $memberStructs = [];
            foreach (array_slice($visibleMembers, 0, 5) as $photo) {
                $memberStructs[] = $photo->toVkApiStruct($this->getUser(), true, (bool) $extended);
            }

            $struct = (object) [
                'type'      => 'photo',
                'source_id' => $tuple['owner'],
                'date'      => $tuple['created'],
                'post_id'   => 0,
                'photos'    => (object) [
                    'count' => sizeof($visibleMembers),
                    'items' => $memberStructs,
                ],
            ];
            $hydratedPhotos[$tuple['id']] = $struct;
            $mediaOwnerIds[] = $tuple['owner'];
        }

        $hydratedVideos = [];
        foreach ($page as $tuple) {
            if ($tuple['type'] !== 'video') {
                continue;
            }

            $video = (new VideosRepo())->get($tuple['id']);
            if (!$video || $video->isDeleted() || !$video->canBeViewedBy($this->getUser())) {
                continue;
            }

            $struct = (object) $video->getApiStructure($this->getUser())->video;
            $struct->type      = "video";
            $struct->source_id = $tuple['owner'];
            $hydratedVideos[$tuple['id']] = $struct;
            $mediaOwnerIds[] = $tuple['owner'];
        }

        if ($extended && !empty($mediaOwnerIds)) {
            foreach (array_unique($mediaOwnerIds) as $ownerId) {
                if ($ownerId > 0) {
                    if (isset($final_profiles[$ownerId])) {
                        continue;
                    }

                    $user = (new UsersRepo())->get($ownerId);
                    if ($user) {
                        $final_profiles[$ownerId] = $user->toVkApiStruct($this->getUser(), $fields);
                    }
                } else {
                    $gid = abs($ownerId);
                    if (isset($final_groups[$gid])) {
                        continue;
                    }

                    $club = (new ClubsRepo())->get($gid);
                    if ($club) {
                        $final_groups[$gid] = $club->toVkApiStruct($this->getUser(), $fields);
                    }
                }
            }
        }

        $final_items = [];
        foreach ($page as $tuple) {
            switch ($tuple['type']) {
                case 'post':
                    if (isset($hydratedPosts[$tuple['id']])) {
                        $final_items[] = $hydratedPosts[$tuple['id']];
                    }
                    break;
                case 'photo':
                    if (isset($hydratedPhotos[$tuple['id']])) {
                        $final_items[] = $hydratedPhotos[$tuple['id']];
                    }
                    break;
                case 'video':
                    if (isset($hydratedVideos[$tuple['id']])) {
                        $final_items[] = $hydratedVideos[$tuple['id']];
                    }
                    break;
            }
        }

        $result = ['items' => $final_items];

        if ($extended) {
            $result['profiles'] = array_values($final_profiles);
            $result['groups']   = array_values($final_groups);
        }

        if (!is_null($next_from)) {
            $result['next_from'] = $next_from;
        }

        # Legacy field mapping for API < 5.0 (VK 3.x clients)
        if (VKAPI_DECL_VER_MAJOR < 5) {
            $result['new_from']   = (string) ($next_from ?? $start_from ?? "1/" . time() . "_1");
            $result['new_offset'] = (int) ($offset + count($final_items));
            $result['next_from']  = $result['new_from'];

            foreach ($result['items'] as &$item) {
                if (is_object($item)) {
                    if (isset($item->id)) {
                        $item->post_id = $item->id;
                    }
                    if (isset($item->owner_id)) {
                        $item->source_id = $item->owner_id;
                    }
                }
            }
            unset($item);

            if (isset($result['profiles'])) {
                foreach ($result['profiles'] as &$p) {
                    if (is_object($p)) {
                        $p->uid = $p->id;
                        $p->photo = $p->photo_50 ?? "";
                        $p->photo_medium_rec = $p->photo_100 ?? $p->photo_50 ?? "";
                    }
                }
                unset($p);
            }

            if (isset($result['groups'])) {
                foreach ($result['groups'] as &$g) {
                    if (is_object($g)) {
                        $g->gid = $g->id;
                        $g->photo = $g->photo_50 ?? "";
                        $g->photo_medium = $g->photo_100 ?? $g->photo_50 ?? "";
                        $g->is_admin ??= 0;
                    }
                }
                unset($g);
            }
        }

        return $result;
    }

    public function getGlobal(string $fields = "", string $start_from = "", int $start_time = 0, int $end_time = 0, int $offset = 0, int $count = 30, int $extended = 1, int $rss = 0, int $return_banned = 0, int $with_alien_wall_posts = 0, int $return_nsfw = 0)
    {
        $this->requireUser();

        $cursor = $this->parseCursor($start_from);

        $cursor[] = empty($start_time) ? 0 : (int) $start_time;
        $cursor[] = empty($end_time) ? PHP_INT_MAX : (int) $end_time;
        $cursor[] = $offset;
        $cursor[] = $count;

        $feed = new Feed($this->getUser(), true, null);
        $posts = $feed->fetchFeed($return_banned != 0, $with_alien_wall_posts != 0, $return_nsfw === 0, "post", $cursor);

        $rposts = [];
        $lastPost = null;

        if ($rss == 1) {
            $feed = new \Bhaktaraz\RSSGenerator\Feed();
            $channel = new \Bhaktaraz\RSSGenerator\Channel();
            $channel->title("Global Feed — " . OPENVK_ROOT_CONF['openvk']['appearance']['name'])
            ->description('OVK Global feed')
            ->url(ovk_scheme(true) . $_SERVER["HTTP_HOST"] . "/feed/all")
            ->appendTo($feed);

            foreach ($posts as $item) {
                $post   = (new PostsRepo())->get($item->id);
                if (!$post || $post->isDeleted() || \openvk\Web\Util\GeoBlock::i()->isBlocked($post)) {
                    continue;
                }

                $output = $post->toRss();
                $output->appendTo($channel);
            }

            header('Content-Type: application/rss+xml; charset=utf-8');

            exit((string) $feed);
        }

        foreach ($posts as $post) {
            $entity = (new PostsRepo())->get($post->id);
            if (!$entity || \openvk\Web\Util\GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            $rposts[] = $post->wall . "_" . $post->virtual_id;
            $lastPost = $post;
        }

        $response = (new Wall())->getById(implode(',', $rposts), $extended, $fields, $this->getUser());

        if ($lastPost) {
            $response->next_from = "{$lastPost->created}_{$lastPost->id}";
        }

        foreach ($response->items as $post) {
            $post->type = "post";
            $post->source_id = $post->owner_id;
        }

        return $response;
    }

    public function getRecommended(string $fields = "", string $start_from = "", int $start_time = 0, int $end_time = 0, int $offset = 0, int $count = 30, int $extended = 1, int $rss = 0, int $return_banned = 0)
    {
        // getGlobal alias
        return $this->getGlobal($fields, $start_from, $start_time, $end_time, $offset, $count, $extended, $rss, $return_banned);
    }

    public function search(string $q = "", int $extended = 1, int $count = 30, int $start_time = 0, int $end_time = 0, string $start_from = "", string $fields = ""): object
    {
        [$cursorTime, $cursorId] = $this->parseCursor($start_from);

        $start_time = empty($start_time) ? 0 : $start_time;
        $end_time = empty($end_time) ? PHP_INT_MAX : $end_time;

        $postsRepo = new PostsRepo();

        $queryBase = DatabaseConnection::i()->getContext()
            ->table("posts")
            ->select("id, created")
            ->where("content LIKE ?", "%{$q}%")
            ->where("deleted", 0)
            ->where("suggested", 0)
            ->where("archived", 0)
            ->where("created <= ?", $cursorTime)
            ->where("created < ? OR id < ?", $cursorTime, $cursorId)
            ->where("? <= created", $start_time)
            ->where("? >= created", $end_time);

        if (!$this->userAuthorized() || $this->getUser()->getNsfwTolerance() === User::NSFW_INTOLERANT) {
            $queryBase->where("nsfw", 0);
        }

        $queryBase->order("created DESC, id DESC");

        $rposts = [];
        $lastPost = null;
        foreach ($queryBase->limit($count) as $post) {
            $entity = $postsRepo->get($post->id);
            if (!$entity || \openvk\Web\Util\GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            $rposts[] = $entity->getPrettyId();
            $lastPost = $post;
        }

        if (empty($rposts)) {
            return (object) [
                "count"      => 0,
                "items"      => [],
                "profiles"   => [],
                "groups"     => [],
                "new_from"   => "0",
                "new_offset" => 0,
            ];
        }

        $response = (new Wall())->getById(implode(',', $rposts), $extended, $fields, $this->getUser());

        if ($lastPost && count($rposts) >= $count) {
            $response->next_from = "{$lastPost->created}_{$lastPost->id}";
        }

        $response->new_from   = (string) ($response->next_from ?? "0");
        $response->new_offset = (int) count($response->items ?? []);

        foreach ($response->items as $post) {
            $post->type = "post";
            $post->source_id = $post->owner_id;
        }

        if (defined("VKAPI_DECL_VER_MAJOR") && VKAPI_DECL_VER_MAJOR < 5) {
            if (isset($response->profiles)) {
                foreach ($response->profiles as &$p) {
                    if (is_object($p)) {
                        $p->uid = $p->id;
                        $p->photo = $p->photo_50 ?? "";
                        $p->photo_medium_rec = $p->photo_100 ?? $p->photo_50 ?? "";
                    }
                }
                unset($p);
            }

            if (isset($response->groups)) {
                foreach ($response->groups as &$g) {
                    if (is_object($g)) {
                        $g->gid = $g->id;
                        $g->photo = $g->photo_50 ?? "";
                        $g->photo_medium = $g->photo_100 ?? $g->photo_50 ?? "";
                        $g->is_admin ??= 0;
                    }
                }
                unset($g);
            }
        }

        return $response;
    }

    public function getByType(string $feed_type = 'top', string $fields = "", int $start_from = 0, int $start_time = 0, int $end_time = 0, int $offset = 0, int $count = 30, int $extended = 0, int $return_banned = 0)
    {
        $this->requireUser();

        switch ($feed_type) {
            case 'top':
                return $this->getGlobal($fields, $start_from, $start_time, $end_time, $offset, $count, $extended, $return_banned);
                break;
            default:
                return $this->get($fields, $start_from, $start_time, $end_time, $offset, $count, $extended);
                break;
        }
    }

    public function getBanned(int $extended = 0, string $fields = "", string $name_case = "nom", int $merge = 0): object
    {
        $this->requireUser();

        $offset = 0;
        $count  = OPENVK_ROOT_CONF['openvk']['preferences']['newsfeed']['ignoredSourcesLimit'] ?? 50;
        $banned = $this->getUser()->getIgnoredSources($offset, $count, ($extended != 1));
        $return_object = (object) [
            'groups'  => [],
            'members' => [],
        ];

        if ($extended == 0) {
            foreach ($banned as $ban) {
                if ($ban > 0) {
                    $return_object->members[] = $ban;
                } else {
                    $return_object->groups[] = $ban;
                }
            }
        } else {
            if ($merge == 1) {
                $return_object = (object) [
                    'count'  => sizeof($banned),
                    'items'  => [],
                ];

                foreach ($banned as $ban) {
                    $return_object->items[] = $ban->toVkApiStruct($this->getUser(), $fields);
                }
            } else {
                $return_object = (object) [
                    'groups'   => [],
                    'profiles' => [],
                ];

                foreach ($banned as $ban) {
                    if ($ban->getRealId() > 0) {
                        $return_object->profiles[] = $ban->toVkApiStruct($this->getUser(), $fields);
                    } else {
                        $return_object->groups[]   = $ban->toVkApiStruct($this->getUser(), $fields);
                    }
                }
            }
        }

        return $return_object;
    }

    public function addBan(string $user_ids = "", string $group_ids = "")
    {
        $this->requireUser();
        $this->willExecuteWriteAction();

        # Formatting input ids
        if (!empty($user_ids)) {
            $user_ids = array_map(function ($el) {
                return (int) $el;
            }, explode(',', $user_ids));
            $user_ids = array_unique($user_ids);
        } else {
            $user_ids = [];
        }

        if (!empty($group_ids)) {
            $group_ids = array_map(function ($el) {
                return abs((int) $el) * -1;
            }, explode(',', $group_ids));
            $group_ids = array_unique($group_ids);
        } else {
            $group_ids = [];
        }

        $ids = array_merge($user_ids, $group_ids);
        if (sizeof($ids) < 1) {
            return 0;
        }

        if (sizeof($ids) > 10) {
            $this->fail(-10, "Limit of 'ids' is 10");
        }

        $config_limit = OPENVK_ROOT_CONF['openvk']['preferences']['newsfeed']['ignoredSourcesLimit'] ?? 50;
        $user_ignores = $this->getUser()->getIgnoredSourcesCount();
        if (($user_ignores + sizeof($ids)) > $config_limit) {
            $this->fail(-50, "Ignoring limit exceeded");
        }

        $entities = get_entities($ids);
        $successes = 0;
        foreach ($entities as $entity) {
            if (!$entity || $entity->getRealId() === $this->getUser()->getRealId() || $entity->isHideFromGlobalFeedEnabled() || $entity->isIgnoredBy($this->getUser())) {
                continue;
            }

            $entity->addIgnore($this->getUser());
            $successes += 1;
        }

        return 1;
    }

    public function deleteBan(string $user_ids = "", string $group_ids = "")
    {
        $this->requireUser();
        $this->willExecuteWriteAction();

        if (!empty($user_ids)) {
            $user_ids = array_map(function ($el) {
                return (int) $el;
            }, explode(',', $user_ids));
            $user_ids = array_unique($user_ids);
        } else {
            $user_ids = [];
        }

        if (!empty($group_ids)) {
            $group_ids = array_map(function ($el) {
                return abs((int) $el) * -1;
            }, explode(',', $group_ids));
            $group_ids = array_unique($group_ids);
        } else {
            $group_ids = [];
        }

        $ids = array_merge($user_ids, $group_ids);
        if (sizeof($ids) < 1) {
            return 0;
        }

        if (sizeof($ids) > 10) {
            $this->fail(-10, "Limit of ids is 10");
        }

        $entities = get_entities($ids);
        $successes = 0;
        foreach ($entities as $entity) {
            if (!$entity || $entity->getRealId() === $this->getUser()->getRealId() || !$entity->isIgnoredBy($this->getUser())) {
                continue;
            }

            $entity->removeIgnore($this->getUser());
            $successes += 1;
        }

        return 1;
    }

    public function getComments(
        int $count = 30,
        string $filters = "post",
        string $reposts = "",
        int $start_time = 0,
        int $end_time = 0,
        int $last_comments = 1,
        int $last_comments_count = 1,
        string $start_from = "",
        string $fields = "",
        int $offset = 0
    ): object {
        $this->requireUser();

        if ($start_from === "0") {
            return (object) [
                "items"     => [],
                "profiles"  => [],
                "groups"    => [],
                "new_from"  => "0",
                "next_from" => "0",
            ];
        }

        $count  = max(1, min(100, $count));
        $offset = max(0, min(1000, $offset));

        if ($start_from !== "" && $offset === 0) {
            if (is_numeric($start_from)) {
                $offset = max(0, (int) $start_from);
            } elseif (strpos($start_from, '_') !== false) {
                $parts = explode('_', $start_from);
                if (is_numeric($parts[0])) {
                    $offset = max(0, (int) $parts[0]);
                }
            } elseif (strpos($start_from, '/') !== false) {
                $parts = explode('/', $start_from);
                $lastPart = end($parts);
                if (is_numeric($lastPart)) {
                    $offset = max(0, (int) $lastPart);
                }
            }
        }
        $offset = max(0, min(1000, $offset));

        $userId = $this->getUser()->getId();

        $subs = DatabaseConnection::i()
            ->getContext()
            ->table("subscriptions")
            ->where("follower", $userId);
        $subscribedWalls = array_map(function ($rel) {
            return $rel->target * ($rel->model === "openvk\Web\Models\Entities\User" ? 1 : -1);
        }, iterator_to_array($subs, false));
        $subscribedWalls[] = $userId;

        $myComments = DatabaseConnection::i()
            ->getContext()
            ->table("comments")
            ->select("target")
            ->where("model", "openvk\\Web\\Models\\Entities\\Post")
            ->where("owner", $userId)
            ->where("deleted", 0);
        $userCommentedTargets = [];
        foreach ($myComments as $mc) {
            $userCommentedTargets[] = (int) $mc->target;
        }

        $commentsQuery = DatabaseConnection::i()
            ->getContext()
            ->table("comments")
            ->select("target, created, owner")
            ->where("model", "openvk\\Web\\Models\\Entities\\Post")
            ->where(Feed::hasVisibleCommentTarget())
            ->where("deleted", 0);

        if ($start_time > 0) {
            $commentsQuery->where("created >= ?", $start_time);
        }
        if ($end_time > 0) {
            $commentsQuery->where("created <= ?", $end_time);
        }

        $commentsQuery->order("id DESC")->limit(max(300, ($offset + $count) * 10));

        $allPostCandidates = [];
        foreach ($commentsQuery as $row) {
            $target = (int) $row->target;
            if (!isset($allPostCandidates[$target])) {
                $allPostCandidates[$target] = (int) $row->created;
            }
        }

        if (empty($allPostCandidates)) {
            return (object) [
                "items"     => [],
                "profiles"  => [],
                "groups"    => [],
                "new_from"  => "0",
                "next_from" => "0",
            ];
        }

        $targetIds = array_keys($allPostCandidates);

        $postsQuery = DatabaseConnection::i()
            ->getContext()
            ->table("posts")
            ->where("id", $targetIds)
            ->where("deleted", 0)
            ->where("suggested", 0)
            ->where("archived", 0);

        if (!empty($userCommentedTargets)) {
            $postsQuery->where("wall IN (?) OR owner = ? OR id IN (?)", $subscribedWalls, $userId, $userCommentedTargets);
        } else {
            $postsQuery->where("wall IN (?) OR owner = ?", $subscribedWalls, $userId);
        }

        $postRows = [];
        foreach ($postsQuery as $post) {
            $postRows[] = [
                "id"   => (int) $post->id,
                "time" => $allPostCandidates[(int) $post->id] ?? (int) $post->created,
            ];
        }

        usort($postRows, fn($a, $b) => $b["time"] <=> $a["time"]);

        $pagedPostRows = array_slice($postRows, $offset, $count);
        $hasMore       = sizeof($postRows) > ($offset + count($pagedPostRows));

        $final_items    = [];
        $final_profiles = [];
        $final_groups   = [];
        $neededUserIds  = [];
        $neededGroupIds = [];

        $wallHandler  = new Wall();
        $commentsRepo = new CommentsRepo();
        $postsRepo    = new PostsRepo();

        foreach ($pagedPostRows as $row) {
            $post = $postsRepo->get($row["id"]);
            if (!$post || !$post->canBeViewedBy($this->getUser())) {
                continue;
            }

            $wallResp = $wallHandler->getById($post->getPrettyId(), 1, $fields, $this->getUser());
            $items = is_object($wallResp) && isset($wallResp->items) ? $wallResp->items : (is_array($wallResp) ? $wallResp : []);
            if (empty($items)) {
                continue;
            }

            $item = $items[0];
            $item->type      = "post";
            $item->source_id = (int) $item->owner_id;
            $item->post_id   = (int) $item->id;

            $rawLastComments = $commentsRepo->getLastCommentsByTarget($post, max(1, $last_comments_count));
            $commentsList    = [];
            foreach ($rawLastComments as $comment) {
                $cOwner   = $comment->getOwner();
                $cOwnerId = $cOwner->getId();
                if ($cOwner instanceof \openvk\Web\Models\Entities\Club) {
                    $cOwnerId = -$cOwnerId;
                    $neededGroupIds[abs($cOwnerId)] = true;
                } else {
                    $neededUserIds[$cOwnerId] = true;
                }

                $commentsList[] = (object) [
                    "id"   => $comment->getId(),
                    "uid"  => $cOwnerId,
                    "text" => $comment->getText(false),
                    "date" => $comment->getPublicationTime()->timestamp(),
                ];
            }

            $canPost = 1;

            try {
                $canPost = (int) $post->canBeCommentedBy($this->getUser());
            } catch (\Throwable $e) {
                bdump($e);
            }

            $commentsCount = $commentsRepo->getCommentsCountByTarget($post);
            $item->comments = (object) [
                "count"    => $commentsCount,
                "can_post" => $canPost,
                "list"     => $commentsList,
            ];

            if (!isset($item->likes) || !is_object($item->likes)) {
                $item->likes = (object) [
                    "count"       => $post->getLikesCount(),
                    "user_likes"  => (int) $post->hasLikeFrom($this->getUser()),
                    "can_publish" => 1,
                ];
            } else {
                $item->likes->user_likes ??= (int) $post->hasLikeFrom($this->getUser());
                $item->likes->can_publish ??= 1;
            }

            $final_items[] = $item;

            if ($item->from_id > 0) {
                $neededUserIds[$item->from_id] = true;
            } elseif ($item->from_id < 0) {
                $neededGroupIds[abs($item->from_id)] = true;
            }

            if ($item->source_id > 0) {
                $neededUserIds[$item->source_id] = true;
            } elseif ($item->source_id < 0) {
                $neededGroupIds[abs($item->source_id)] = true;
            }

            if (is_object($wallResp)) {
                foreach ($wallResp->profiles ?? [] as $prof) {
                    $pid = $prof->id ?? $prof->uid ?? null;
                    if ($pid) {
                        $final_profiles[$pid] = $prof;
                    }
                }
                foreach ($wallResp->groups ?? [] as $grp) {
                    $gid = $grp->id ?? $grp->gid ?? null;
                    if ($gid) {
                        $final_groups[$gid] = $grp;
                    }
                }
            }
        }

        $usersRepo = new UsersRepo();
        foreach (array_keys($neededUserIds) as $uId) {
            if (isset($final_profiles[$uId])) {
                continue;
            }
            $u = $usersRepo->get($uId);
            if ($u && !$u->isDeleted()) {
                $final_profiles[$uId] = (object) [
                    "id"               => $u->getId(),
                    "uid"              => $u->getId(),
                    "first_name"       => $u->getFirstName(),
                    "last_name"        => $u->getLastName(),
                    "sex"              => $u->isFemale() ? 1 : ($u->isNeutral() ? 0 : 2),
                    "photo"            => $u->getAvatarURL(),
                    "photo_rec"        => $u->getAvatarURL(),
                    "photo_50"         => $u->getAvatarURL(),
                    "photo_100"        => $u->getAvatarURL("tiny"),
                    "photo_medium_rec" => $u->getAvatarURL("tiny"),
                    "screen_name"      => $u->getShortCode(),
                    "online"           => (int) $u->isOnline(),
                ];
            }
        }

        $clubsRepo = new ClubsRepo();
        foreach (array_keys($neededGroupIds) as $gId) {
            if (isset($final_groups[$gId])) {
                continue;
            }
            $g = $clubsRepo->get($gId);
            if ($g) {
                $final_groups[$gId] = (object) [
                    "id"           => $g->getId(),
                    "gid"          => $g->getId(),
                    "name"         => $g->getName(),
                    "photo"        => $g->getAvatarURL(),
                    "photo_50"     => $g->getAvatarURL(),
                    "photo_medium" => $g->getAvatarURL("tiny"),
                    "photo_100"    => $g->getAvatarURL("tiny"),
                    "is_admin"     => (int) $g->canBeModifiedBy($this->getUser()),
                ];
            }
        }

        foreach ($final_profiles as &$p) {
            $p->uid ??= $p->id;
            $p->photo ??= $p->photo_50 ?? "";
            $p->photo_medium_rec ??= $p->photo_100 ?? $p->photo_50 ?? $p->photo ?? "";
        }

        foreach ($final_groups as &$g) {
            $g->gid ??= $g->id;
            $g->photo ??= $g->photo_50 ?? "";
            $g->photo_medium ??= $g->photo_100 ?? $g->photo_50 ?? $g->photo ?? "";
            $g->is_admin ??= 0;
        }

        $result = [
            "items"    => $final_items,
            "profiles" => array_values($final_profiles),
            "groups"   => array_values($final_groups),
        ];

        if ($hasMore && !empty($pagedPostRows) && !empty($final_items)) {
            $nextFrom = (string) ($offset + count($pagedPostRows));
            $result["next_from"] = $nextFrom;
            $result["new_from"]  = $nextFrom;
        } else {
            $result["new_from"]  = "0";
            $result["next_from"] = "0";
        }

        return (object) $result;
    }

    public function saveList(?string $title = null, ?int $list_id = null, ?int $no_reposts = null, ?string $source_ids = null)
    {
        return 1;

        $this->requireUser();
        $this->willExecuteWriteAction();

        $list = null;
        $changes = 0;

        if ($list_id != null) {
            $list = CustomFeeds::getById($list_id);
        } else {
            $list = CustomFeeds::addNew();
            $list->setOwner($this->getUser()->getRealId());

            $changes = 1;
        }

        if (!$list || $list->isDeleted() || !$list->canBeEditedBy($this->getUser())) {
            $this->fail(15, "Access denied");
        }
        if (!$list->isCustomFeed()) {
            $this->fail(15, "Access denied");
        }

        if ($title && iconv_strlen($title) > 0) {
            $list->setTitle($title);
            $changes += 1;
        }

        if ($changes > 0) {
            $list->save();
        }

        if ($source_ids) {
            try {
                $list->clear();
                $entities = get_entities(explode(",", $source_ids));

                foreach ($entities as $item) {
                    $list->addItem($item);
                }
            } catch (\Throwable $e) {
                $this->fail(10, "Invalid source_ids.");
            }
        }

        if (!$list_id && !$list->isImported($this->getUser())) {
            $list->toggleImport($this->getUser(), true);
        }

        return $list->getId();
    }

    public function deleteList(int $list_id)
    {
        return 1;

        $this->requireUser();
        $this->willExecuteWriteAction();

        $list = CustomFeeds::getById($list_id);

        if (!$list || $list->isDeleted() || !$list->canBeEditedBy($this->getUser())) {
            $this->fail(15, "Access denied");
        }

        if (!$list->isCustomFeed()) {
            $this->fail(15, "Access denied");
        }

        $list->isolate();
        $list->delete();

        return 1;
    }

    public function toggleListSubscription(int $list_id, ?int $group_id = null, int $add = 1)
    {
        return 1;

        $this->requireUser();
        $this->willExecuteWriteAction();

        $list = CustomFeeds::getById($list_id);
        $isAdded = $list->isImported($this->getUser());

        if (!$list || $list->isDeleted() || !$list->canBeViewedBy($this->getUser())) {
            $this->fail(15, "Access denied");
        }

        if (!$list->isCustomFeed()) {
            $this->fail(15, "Access denied");
        }

        if ($add === 1 && !$isAdded) {
            $list->toggleImport($this->getUser(), true);
        }

        if ($add === 0 && $isAdded) {
            $list->toggleImport($this->getUser(), false);
        }

        return 1;
    }

    public function getLists(int $extended = 0): object
    {
        $payload = (object) [
            "count" => 0,
            "items" => [],
        ];
        return $payload;

        $lists = iterator_to_array(CustomFeeds::get($this->getUser()));
        $payload->count = sizeof($lists);

        foreach ($lists as $item) {
            $payload->items[] = $item->toVkApiStructOfFeed($this->getUser());
        }

        if ($extended === 1) {
            $ownerIds = [];
            $payload->profiles = [];
            $payload->groups = [];

            foreach ($payload->items as $item) {
                $source_ids = $item->source_ids;

                foreach ($source_ids as $item2) {
                    $ownerIds[] = $item2;
                }
            }

            $ownerIds = array_unique($ownerIds);
            $owners = get_entities($ownerIds);

            foreach ($owners as $item) {
                if ($item->getRealId() > 0) {
                    $payload->profiles[] = $item->toVkApiStruct($this->getUser());
                } else {
                    $payload->groups[] = $item->toVkApiStruct($this->getUser());
                }
            }
        }

        return $payload;
    }
}
