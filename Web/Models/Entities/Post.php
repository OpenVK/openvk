<?php

declare(strict_types=1);

namespace openvk\Web\Models\Entities;

use Chandler\Database\DatabaseConnection as DB;
use openvk\Web\Models\Repositories\{Clubs, Users};
use openvk\Web\Models\RowModel;
use openvk\Web\Models\Entities\Notifications\LikeNotification;

class Post extends Postable
{
    use Traits\TRichText;
    protected $tableName = "posts";
    public $shortName    = "wall";
    protected $upperNodeReferenceColumnName = "wall";

    private function setLikeRecursively(bool $liked, User $user, int $depth): void
    {
        $searchData = [
            "origin" => $user->getId(),
            "model"  => static::class,
            "target" => $this->getRecord()->id,
        ];

        if ((DB::i()->getContext()->table("likes")->where($searchData)->count("*") > 0) !== $liked) {
            if ($this->getOwner(false)->getId() !== $user->getId() && !($this->getOwner() instanceof Club)) {
                (new LikeNotification($this->getOwner(false), $this, $user, time()))->emit();
            }

            parent::setLike($liked, $user);
        }

        if ($depth < ovkGetQuirk("wall.repost-liking-recursion-limit")) {
            foreach ($this->getChildren() as $attachment) {
                if ($attachment instanceof Post) {
                    $attachment->setLikeRecursively($liked, $user, $depth + 1);
                }
            }
        }
    }

    /**
     * May return fake owner (group), if flags are [1, (*)]
     *
     * @param bool $honourFlags - check flags
     */
    public function getOwner(bool $honourFlags = true, bool $real = false): RowModel
    {
        if ($honourFlags && $this->isPostedOnBehalfOfGroup()) {
            if ($this->getRecord()->wall < 0) {
                return (new Clubs())->get(abs($this->getRecord()->wall));
            }
        }

        return parent::getOwner($real);
    }

    public function getInteractionOwner(): ?User
    {
        $owner = $this->getWallOwner();

        return $owner instanceof User ? $owner : null;
    }

    public function getPrettyId(): string
    {
        return $this->getRecord()->wall . "_" . $this->getVirtualId();
    }

    public function getTargetWall(): int
    {
        return $this->getRecord()->wall;
    }

    public function getWallOwner()
    {
        $w = $this->getRecord()->wall;
        if ($w < 0) {
            return (new Clubs())->get(abs($w));
        }

        return (new Users())->get($w);
    }

    public function getRepostCount(): int
    {
        $id = $this->getRecord()->id;
        $key = static::class . ":" . $id;
        if (array_key_exists($key, self::$preloadedRepostsCount)) {
            return self::$preloadedRepostsCount[$key];
        }

        return (int) DB::i()->getContext()
            ->table("attachments")
            ->where([
                "attachable_id"   => $id,
                "attachable_type" => static::class,
            ])
            ->count("*");
    }

    public function isPinned(): bool
    {
        return (bool) $this->getRecord()->pinned;
    }

    public function hasSource(): bool
    {
        return $this->getRecord()->source != null;
    }

    public function getSource(bool $format = false)
    {
        $orig_source = $this->getRecord()->source;
        if (!str_contains($orig_source, "https://") && !str_contains($orig_source, "http://")) {
            $orig_source = "https://" . $orig_source;
        }

        if (!$format) {
            return $orig_source;
        }

        return $this->formatLinks($orig_source);
    }

    public function setSource(string $source)
    {
        $result = check_copyright_link($source);

        $this->stateChanges("source", $source);
    }

    public function resetSource()
    {
        $this->stateChanges("source", null);
    }

    public function getVkApiCopyright(): object
    {
        return (object) [
            'id'   => 0,
            'link' => $this->getSource(false),
            'name' => $this->getSource(false),
            'type' => 'link',
        ];
    }

    public function isAd(): bool
    {
        return (bool) $this->getRecord()->ad;
    }

    public function getFlags(): int
    {
        return $this->getRecord()->flags;
    }
    public function isPostedOnBehalfOfGroup(): bool
    {
        return ($this->getRecord()->flags & 0b10000000) > 0;
    }

    public function isSigned(): bool
    {
        return ($this->getRecord()->flags & 0b01000000) > 0;
    }

    public function isDeactivationMessage(): bool
    {
        return (($this->getRecord()->flags & 0b00100000) != 0x0) && ($this->getRecord()->wall > 0);
    }

    public function isUpdateAvatarMessage(): bool
    {
        return (($this->getRecord()->flags & 0b00010000) != 0x0) && ($this->getRecord()->wall > 0);
    }

    public function isExplicit(): bool
    {
        return (bool) $this->getRecord()->nsfw;
    }

    public function isDeleted(): bool
    {
        return (bool) $this->getRecord()->deleted;
    }

    public function isArchived(): bool
    {
        return (bool) $this->getRecord()->archived;
    }

    public function setArchived(bool $archived): void
    {
        $this->stateChanges("archived", $archived ? 1 : 0);

        if ($archived && $this->isPinned()) {
            $this->stateChanges("pinned", false);
        }
    }

    public function getOwnerPost(): int
    {
        return $this->getOwner(false)->getId();
    }

    public function getPlatform(bool $forAPI = false): ?string
    {
        $platform = $this->getRecord()->api_source_name;
        return $forAPI ? \openvk\VKAPI\ClientRegistry::getPlatformForApi($platform) : $platform;
    }

    public function getPlatformDetails(): array
    {
        return \openvk\VKAPI\ClientRegistry::getDetails($this->getPlatform());
    }

    public function getPostSourceInfo(): array
    {
        $post_source = ["type" => "vk"];
        if ($this->getPlatform(true) !== null) {
            $post_source = [
                "type" => "api",
                "platform" => $this->getPlatform(true),
            ];
        }

        if ($this->isUpdateAvatarMessage()) {
            $post_source['data'] = 'profile_photo';
        }

        return $post_source;
    }

    public function getVkApiType(): string
    {
        $type = 'post';
        if ($this->getSuggestionType() != 0) {
            $type = 'suggest';
        }

        return $type;
    }

    public function pin(): void
    {
        DB::i()
            ->getContext()
            ->table("posts")
            ->where([
                "wall"   => $this->getTargetWall(),
                "pinned" => true,
            ])
            ->update(["pinned" => false]);

        $this->stateChanges("pinned", true);
        $this->save();
    }

    public function unpin(): void
    {
        $this->stateChanges("pinned", false);
        $this->save();
    }

    public function canBePinnedBy(?User $user = null): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->getTargetWall() < 0) {
            $club = (new Clubs())->get(abs($this->getTargetWall()));

            return $club?->canBeModifiedBy($user) ?? false;
        }

        return $this->getTargetWall() === $user->getId();
    }

    public function canCloseComments(?User $user): bool
    {
        return $this->canBePinnedBy($user);
    }

    public function canBeArchivedBy(?User $user = null): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->getTargetWall() < 0) {
            $club = $this->getWallOwner();

            return $club?->canBeModifiedBy($user) ?? false;
        }

        return $this->getTargetWall() === $user->getId();
    }

    public function canBeDeletedBy(?User $user = null): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->getTargetWall() < 0) {
            $wallOwner = $this->getWallOwner();
            if (!$wallOwner?->canBeModifiedBy($user) && $wallOwner?->getWallType() != 1 && $this->getSuggestionType() == 0) {
                return false;
            }
        }

        return $this->getOwnerPost() === $user->getId() || $this->canBePinnedBy($user);
    }

    public function setContent(string $content): void
    {
        if (ctype_space($content)) {
            throw new \LengthException("Content length must be at least 1 character (not counting whitespaces).");
        } elseif (iconv_strlen($content) > OPENVK_ROOT_CONF["openvk"]["preferences"]["wall"]["postSizes"]["maxSize"]) {
            throw new \LengthException("Content is too large.");
        }

        $this->stateChanges("content", $content);
    }

    public function toggleLike(User $user): bool
    {
        $liked = parent::toggleLike($user);

        if (!$user->isPrivateLikes() && $this->getOwner(false)->getId() !== $user->getId() && !($this->getOwner() instanceof Club)) {
            (new LikeNotification($this->getOwner(false), $this, $user, time()))->emit();
        }

        foreach ($this->getChildren() as $attachment) {
            if ($attachment instanceof Post) {
                $attachment->setLikeRecursively($liked, $user, 2);
            }
        }

        return $liked;
    }

    public function setLike(bool $liked, User $user): void
    {
        $this->setLikeRecursively($liked, $user, 1);
    }

    public function deletePost(): void
    {
        $this->setDeleted(1);
        $this->unwire();
        $this->save();
    }

    public function canBeViewedBy(?User $user = null): bool
    {
        if ($this->isDeleted()) {
            return false;
        }

        return $this->getWallOwner()->canBeViewedBy($user);
    }

    public function getSuggestionType()
    {
        return $this->getRecord()->suggested;
    }

    public function getPageURL(): string
    {
        return "/wall" . $this->getPrettyId();
    }

    public function toNotifApiStruct()
    {
        $res = (object) [];

        $res->id      = $this->getVirtualId();
        $res->owner_id = $res->to_id = $this->getWallOwner()->getRealId();
        $res->from_id = $this->getOwner()->getRealId();
        $res->date    = $this->getPublicationTime()->timestamp();
        $res->text    = $this->getText(false);
        $res->attachments = [];

        $res->copy_owner_id = null; # todo
        $res->copy_post_id  = null; # todo

        return $res;
    }

    public function toApiAttachment(?User $user = null): array
    {
        $res = (object) [];

        $res->id       = $this->getVirtualId();
        $res->owner_id = $res->to_id = $this->getWallOwner()->getRealId();
        $res->from_id  = $this->getOwner()->getRealId();
        $res->date     = $this->getPublicationTime()->timestamp();
        $res->text     = $this->getText(false);
        $res->attachments = [];

        $author = $this->getOwner();
        $res->author_name   = $author ? $author->getCanonicalName() : "";
        $res->author_avatar = $author ? $author->getAvatarUrl("mid") : "";

        if (!$this->isArchived()) {
            try {
                $layoutData = $this->getChildrenWithLayout(380);
                $tiles = [];
                foreach ($layoutData->tiles as $tile) {
                    $item = $tile[2];
                    $type = ($item instanceof \openvk\Web\Models\Entities\Photo) ? "photo" : (($item instanceof \openvk\Web\Models\Entities\Video) ? "video" : "unknown");

                    $tilePayload = null;
                    if ($type === "photo") {
                        $tilePayload = $item->toVkApiStruct($user, true, false);
                    } elseif ($type === "video") {
                        $vStruct = $item->toVkApiStruct($user);
                        $tilePayload = is_object($vStruct) && isset($vStruct->video) ? (object) $vStruct->video : (is_array($vStruct) && isset($vStruct['video']) ? (object) $vStruct['video'] : $vStruct);
                        if (is_object($tilePayload)) {
                            $thumb = $item->getThumbnailURL();
                            $tilePayload->thumbnail = $thumb;
                            $tilePayload->photo_320 = $thumb;
                            $tilePayload->photo_130 = $thumb;
                        }
                    }

                    $tiles[] = (object) [
                        "width"  => $tile[0],
                        "height" => $tile[1],
                        "float"  => $tile[3],
                        "type"   => $type,
                        $type    => $tilePayload,
                    ];
                }

                $extras = [];
                foreach ($layoutData->extras as $extra) {
                    if ($extra instanceof \openvk\Web\Models\Entities\Audio) {
                        $extras[] = (object) [
                            "type"  => "audio",
                            "audio" => $extra->toVkApiStruct($user),
                        ];
                    } elseif ($extra instanceof \openvk\Web\Models\Entities\Document) {
                        $extras[] = (object) [
                            "type" => "doc",
                            "doc"  => $extra->toVkApiStruct($user),
                        ];
                    } elseif ($extra instanceof \openvk\Web\Models\Entities\Poll) {
                        $extras[] = (object) [
                            "type" => "poll",
                            "poll" => $extra->toVkApiStruct($user),
                        ];
                    }
                }

                $res->layout = (object) [
                    "width"  => $layoutData->width,
                    "height" => $layoutData->height,
                    "tiles"  => $tiles,
                    "extras" => $extras,
                ];
            } catch (\Throwable $e) {
                // Ignore layout errors
            }

            foreach ($this->getChildren() as $attachment) {
                if ($attachment instanceof \openvk\Web\Models\Entities\Photo) {
                    if ($attachment->isDeleted()) {
                        continue;
                    }
                    $res->attachments[] = (object) [
                        "type"  => "photo",
                        "photo" => $attachment->toVkApiStruct($user, true, false),
                    ];
                } elseif ($attachment instanceof \openvk\Web\Models\Entities\Video) {
                    $vStruct = $attachment->toVkApiStruct($user);
                    $vObj = is_object($vStruct) && isset($vStruct->video) ? (object) $vStruct->video : (is_array($vStruct) && isset($vStruct['video']) ? (object) $vStruct['video'] : $vStruct);
                    if (is_object($vObj)) {
                        $thumb = $attachment->getThumbnailURL();
                        $vObj->thumbnail = $thumb;
                        $vObj->photo_320 = $thumb;
                        $vObj->photo_130 = $thumb;
                    }
                    $res->attachments[] = (object) [
                        "type"  => "video",
                        "video" => $vObj,
                    ];
                } elseif ($attachment instanceof \openvk\Web\Models\Entities\Audio) {
                    $res->attachments[] = (object) [
                        "type"  => "audio",
                        "audio" => $attachment->toVkApiStruct($user),
                    ];
                } elseif ($attachment instanceof \openvk\Web\Models\Entities\Document) {
                    $res->attachments[] = (object) [
                        "type" => "doc",
                        "doc"  => $attachment->toVkApiStruct($user),
                    ];
                } elseif ($attachment instanceof \openvk\Web\Models\Entities\Poll) {
                    $res->attachments[] = (object) [
                        "type" => "poll",
                        "poll" => $attachment->toVkApiStruct($user),
                    ];
                } elseif ($attachment instanceof \openvk\Web\Models\Entities\Messages\Sticker) {
                    $res->attachments[] = (object) [
                        "type"    => "sticker",
                        "sticker" => (object) $attachment->toVkApiStruct($user),
                    ];
                }
            }
        }

        $res->copy_owner_id = null; # todo
        $res->copy_post_id  = null; # todo

        return [
            "type" => "wall",
            "wall" => $res,
        ];
    }

    public function canBeEditedBy(?User $user = null): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->isDeactivationMessage() || $this->isUpdateAvatarMessage()) {
            return false;
        }

        if ($this->getTargetWall() > 0) {
            return $this->getPublicationTime()->timestamp() + WEEK > time() && $user->getId() == $this->getOwner(false)->getId();
        } else {
            if ($this->isPostedOnBehalfOfGroup()) {
                return $this->getWallOwner()->canBeModifiedBy($user);
            } else {
                return $user->getId() == $this->getOwner(false)->getId();
            }
        }

        return $user->getId() == $this->getOwner(false)->getId();
    }

    public function toRss(): \Bhaktaraz\RSSGenerator\Item
    {
        $domain = ovk_scheme(true) . $_SERVER["HTTP_HOST"];
        $description = $this->getText(false);
        $title = str_replace("\n", "", ovk_proc_strtr($description, 79));
        $description_html = $description;
        $url = $domain . "/wall" . $this->getPrettyId();

        if ($this->isUpdateAvatarMessage()) {
            $title = tr('upd_in_general');
        }
        if ($this->isDeactivationMessage()) {
            $title = tr('post_deact_in_general');
        }

        $author = $this->getOwner();
        $target_wall = $this->getWallOwner();
        $author_name = escape_html($author->getCanonicalName());
        if ($this->isExplicit()) {
            $title = 'NSFW: ' . $title;
        }

        foreach ($this->getChildren() as $child) {
            if ($child instanceof Photo) {
                $child_page = $domain . $child->getPageURL();
                $child_url = $child->getURL();
                $description_html .= "<br /><a href='$child_page'><img src='$child_url'></a><br />";
            } elseif ($child instanceof Video) {
                $child_page = $domain . '/video' . $child->getPrettyId();

                if ($child->getType() != 1) {
                    $description_html .= "" .
                    "<br />" .
                    "<video width=\"320\" height=\"240\" controls><source src=\"" . $child->getURL() . "\" type=\"video/mp4\"></video><br />" .
                    "<b>" . escape_html($child->getName()) . "</b><br />";
                } else {
                    $description_html .= "" .
                    "<br />" .
                    "<a href=\"" . $child->getVideoDriver()->getURL() . "\"><b>" . escape_html($child->getName()) . "</b></a><br />";
                }
            } elseif ($child instanceof Audio) {
                if (!$child->isWithdrawn()) {
                    $description_html .= "<br />"
                    . "<b>" . escape_html($child->getName()) . "</b>:"
                    . "<br />"
                    . "<audio controls>"
                    . "<source src=\"" . $child->getOriginalURL() . "\" type=\"audio/mpeg\"></audio>"
                    . "<br />";
                }
            } elseif ($child instanceof Poll) {
                $description_html .= "<br />" . tr('poll') . ": " . escape_html($child->getTitle());
            } elseif ($child instanceof Note) {
                $description_html .= "<br />" . tr('note') . ": " . escape_html($child->getName());
            }
        }

        $description_html .= "<br />" . tr('author') . ": <img width='15px' src='" . $author->getAvatarURL() . "'><a href='" . $author->getURL() . "'>" . $author_name . "</a>";

        if ($target_wall->getRealId() != $author->getRealId()) {
            $description_html .= "<br />" . tr('on_wall') . ": <img width='15px' src='" . $target_wall->getAvatarURL() . "'><a href='" . $target_wall->getURL() . "'>" . escape_html($target_wall->getCanonicalName()) . "</a>";
        }

        if ($this->isSigned()) {
            $signer = $this->getOwner(false);
            $description_html .= "<br />" . tr('sign_short') . ": <img width='15px' src='" . $signer->getAvatarURL() . "'><a href='" . $signer->getURL() . "'>" . escape_html($signer->getCanonicalName()) . "</a>";
        }

        if ($this->hasSource()) {
            $description_html .= "<br />" . tr('source') . ": " . escape_html($this->getSource());
        }

        $item = new \Bhaktaraz\RSSGenerator\Item();
        $item->title($title)
        ->url($url)
        ->guid($url)
        ->creator($author_name)
        ->pubDate($this->getPublicationTime()->timestamp())
        ->content(str_replace("\n", "<br />", $description_html));

        return $item;
    }

    public function getGeo(): ?object
    {
        if (!$this->getRecord()->geo) {
            return null;
        }

        return (object) json_decode($this->getRecord()->geo, true, JSON_UNESCAPED_UNICODE);
    }

    public function setGeo($encoded_object): void
    {
        $final_geo = $encoded_object['name'];
        $neutral_names = ["Россия", "Russia", "Росія", "Россія", "Украина", "Ukraine", "Україна", "Украіна"];
        foreach ($neutral_names as $name) {
            if (str_contains($final_geo, $name . ", ")) {
                $final_geo = str_replace($name . ", ", "", $final_geo);
            }
        }

        $encoded_object['name'] = ovk_proc_strtr($final_geo, 255);
        $encoded = json_encode($encoded_object);
        $this->stateChanges("geo", $encoded);
    }

    public function getLat(): ?float
    {
        return (float) $this->getRecord()->geo_lat ?? null;
    }

    public function getLon(): ?float
    {
        return (float) $this->getRecord()->geo_lon ?? null;
    }

    public function getVkApiGeo(): object
    {
        return (object) [
            'type'  => 'point',
            'coordinates' => $this->getLat() . ',' . $this->getLon(),
            'name' => $this->getGeo()->name,
        ];
    }

    public function getAccessKey(): ?string
    {
        return null;
    }

    public function getViews(): ?int
    {
        $key = static::class . ":" . $this->getId();
        if (array_key_exists($key, self::$preloadedViewsCount)) {
            return self::$preloadedViewsCount[$key];
        }

        $edb = eventdb();
        if (!$edb) {
            return null;
        }

        return $edb->getContext()->table('postViews')->where('post', $this->getId())->where('verified', 1)->count('*');
    }

    /**
     * Batch-preloads post metadata (owners, wall owners, avatars, likes, comments, reposts, attachments, optional views)
     * to eliminate N+1 SQL queries when rendering walls, feeds, and VK API wall.get responses.
     *
     * @param Post[] $posts
     */
    public static function preloadMeta(array $posts, ?User $viewer = null, bool $withViews = false, bool $withAvatars = true): void
    {
        if (empty($posts)) {
            return;
        }

        $postIds = [];
        $userIds = [];
        $clubIds = [];
        $model = static::class;

        foreach ($posts as $post) {
            if (!$post instanceof Post) {
                continue;
            }

            $id = (int) $post->getId();
            $postIds[$id] = $id;

            $rec = $post->getRecord();
            $ownerId = (int) $rec->owner;
            if ($ownerId > 0) {
                $userIds[$ownerId] = $ownerId;
            } elseif ($ownerId < 0) {
                $clubIds[-$ownerId] = -$ownerId;
            }

            $wallId = (int) $rec->wall;
            if ($wallId > 0) {
                $userIds[$wallId] = $wallId;
            } elseif ($wallId < 0) {
                $clubIds[-$wallId] = -$wallId;
            }
        }

        if (empty($postIds)) {
            return;
        }

        $postIdsList = array_values($postIds);

        if (!empty($userIds)) {
            $hydratedUsers = (new Users())->getByIds(array_values($userIds));
            if ($withAvatars && !empty($hydratedUsers)) {
                User::preloadAvatars($hydratedUsers);
            }
        }
        if (!empty($clubIds)) {
            (new Clubs())->getByIds(array_values($clubIds));
        }

        $conn = DB::i()->getConnection();

        // Initialize defaults so posts with 0 rows never fall back to per-post queries
        $viewerId = $viewer?->getId();
        foreach ($postIdsList as $pid) {
            $k = "{$model}:{$pid}";
            self::$preloadedLikesCount[$k] = 0;
            self::$preloadedCommentsCount[$k] = 0;
            self::$preloadedRepostsCount[$k] = 0;
            self::$preloadedAttachments[$k] = [];
            if ($viewerId !== null) {
                self::$preloadedUserLikes["{$k}:{$viewerId}"] = false;
            }
        }

        foreach ($conn->query(
            "SELECT `target`, COUNT(DISTINCT `origin`) AS `cnt` FROM `likes` WHERE `model` = ? AND `target` IN (?) GROUP BY `target`",
            $model,
            $postIdsList
        ) as $row) {
            self::$preloadedLikesCount["{$model}:{$row->target}"] = (int) $row->cnt;
        }

        if ($viewerId !== null) {
            foreach ($conn->query(
                "SELECT `target` FROM `likes` WHERE `origin` = ? AND `model` = ? AND `target` IN (?)",
                $viewerId,
                $model,
                $postIdsList
            ) as $row) {
                self::$preloadedUserLikes["{$model}:{$row->target}:{$viewerId}"] = true;
            }
        }

        foreach ($conn->query(
            "SELECT `target`, COUNT(*) AS `cnt` FROM `comments` WHERE `model` = ? AND `deleted` = 0 AND `target` IN (?) GROUP BY `target`",
            $model,
            $postIdsList
        ) as $row) {
            self::$preloadedCommentsCount["{$model}:{$row->target}"] = (int) $row->cnt;
        }

        foreach ($conn->query(
            "SELECT `attachable_id`, COUNT(*) AS `cnt` FROM `attachments` WHERE `attachable_type` = ? AND `attachable_id` IN (?) GROUP BY `attachable_id`",
            $model,
            $postIdsList
        ) as $row) {
            self::$preloadedRepostsCount["{$model}:{$row->attachable_id}"] = (int) $row->cnt;
        }

        foreach ($conn->query(
            "SELECT `target_id`, `attachable_type`, `attachable_id` FROM `attachments` WHERE `target_type` = ? AND `target_id` IN (?)",
            $model,
            $postIdsList
        ) as $row) {
            self::$preloadedAttachments["{$model}:{$row->target_id}"][] = [
                "attachable_type" => (string) $row->attachable_type,
                "attachable_id"   => (int) $row->attachable_id,
            ];
        }

        if ($withViews) {
            $edb = eventdb();
            if (!$edb) {
                foreach ($postIdsList as $pid) {
                    self::$preloadedViewsCount["{$model}:{$pid}"] = null;
                }
            } else {
                foreach ($postIdsList as $pid) {
                    self::$preloadedViewsCount["{$model}:{$pid}"] = 0;
                }
                foreach ($edb->getConnection()->query(
                    "SELECT `post`, COUNT(*) AS `cnt` FROM `postViews` WHERE `verified` = 1 AND `post` IN (?) GROUP BY `post`",
                    $postIdsList
                ) as $row) {
                    self::$preloadedViewsCount["{$model}:{$row->post}"] = (int) $row->cnt;
                }
            }
        }
    }
}
