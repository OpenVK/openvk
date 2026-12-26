<?php

declare(strict_types=1);

namespace openvk\Web\Models\Entities;

use openvk\Web\Util\DateTime;
use openvk\Web\Models\RowModel;
use openvk\Web\Models\Entities\User;
use openvk\Web\Models\Repositories\Users;
use openvk\Web\Models\Repositories\Clubs;
use openvk\Web\Models\Repositories\Comments;
use Chandler\Database\DatabaseConnection as DB;
use Nette\InvalidStateException as ISE;
use Nette\Database\Table\Selection;

abstract class Postable extends Attachable
{
    use Traits\TAttachmentHost;
    use Traits\TOwnable;
    /**
    * Column name, that references to an object, that
    * is hieararchically higher than this Postable.
    *
    * For example: Images belong to User, but Posts belong to Wall.
    * Formally users still own posts, but walls also own posts and they are
    * their direct parent.
    *
    * @var string
    */
    public $shortName = "undefined";
    protected $upperNodeReferenceColumnName = "owner";
    protected $containsContextColumns = false;
    protected $hasVirtualIdColumns = true;
    /**
     * Indicates whether access to this entity was authorized via a valid access key.
     * When true, canBeViewedBy() allows viewing even if the owner's profile is private.
     */
    protected bool $accessKeyProvided = false;

    protected static array $preloadedLikesCount = [];
    protected static array $preloadedUserLikes = [];
    protected static array $preloadedCommentsCount = [];
    protected static array $preloadedRepostsCount = [];
    protected static array $preloadedViewsCount = [];

    protected function hasColumn(string $name): bool
    {
        $record = $this->getRecord();
        if ($record === null) {
            return false;
        }

        return array_key_exists($name, $record->toArray());
    }

    public const COMMENTABLE_EVERYBODY = 0;
    public const COMMENTABLE_FRIENDS = 1;
    public const COMMENTABLE_ONLY_ME = 2;

    private function getTable(): Selection
    {
        return DB::i()->getContext()->table($this->tableName);
    }

    public function getOwner(bool $real = false): RowModel
    {
        $oid = (int) $this->getRecord()->owner;

        if (!$real && $this->hasContext()) {
            $oid = (int) $this->getContextId();
        }

        if (!$real && $this->isAnonymous()) {
            $oid = (int) OPENVK_ROOT_CONF["openvk"]["preferences"]["wall"]["anonymousPosting"]["account"];
        }

        if ($real) {
            $oid = abs($oid);
        }

        if ($oid > 0) {
            return (new Users())->get($oid);
        } else {
            return (new Clubs())->get($oid * -1);
        }
    }

    public function getInteractionOwner(): ?User
    {
        $owner = $this->getOwner();

        return $owner instanceof User ? $owner : null;
    }

    public function getSecondOwner(): RowModel
    {
        if (!$this->hasContext()) {
            return null;
        }

        if ($this->getRecord()->context_admin == 0) {
            return null;
        }

        $oid = (int) $this->getContextId();

        return (new Clubs())->get($oid * -1);
    }

    public function isUnderContextAndFromAdmin()
    {
        return $this->getRecord()->context_admin == 1;
    }

    public function getVirtualId(): int
    {
        if ($this->hasVirtualIdColumns === false) {
            return $this->getId();
        }

        return $this->getRecord()->virtual_id;
    }

    public function getContextVirtualId(): int
    {
        return $this->getRecord()->context_vid;
    }

    public function getCompromiseVirtualId(): int
    {
        if ($this->hasContext()) {
            return $this->getContextVirtualId();
        } else {
            return $this->getVirtualId();
        }
    }

    public function getPrettyId(): string
    {
        $real = false;
        if (!$real && $this->hasContext()) {
            return $this->getContextId() . "_" . $this->getContextVirtualId();
        }

        return $this->getRecord()->owner . "_" . $this->getVirtualId();
    }

    public function getPrettyIdWithKey(): string
    {
        if ($this->getAccessKey() != null) {
            return $this->getPrettyId() . "_" . $this->getAccessKey();
        }

        return $this->getPrettyId();
    }

    public function getPublicationTime(): DateTime
    {
        return new DateTime($this->getRecord()->created);
    }

    public function getEditTime(): ?DateTime
    {
        $edited = $this->getRecord()->edited;
        if (is_null($edited)) {
            return null;
        }

        return new DateTime($edited);
    }

    public function getComments(int $page, ?int $perPage = null, string $sort = "ASC"): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;
        return (new Comments())->getCommentsByTarget($this, ($page - 1) * $perPage, $perPage, $sort);
    }

    public function getCommentsViaOffset(int $offset, ?int $perPage = null, string $sort = "ASC"): \Traversable
    {
        return (new Comments())->getCommentsByTarget($this, $offset, $perPage, $sort);
    }

    public function getCommentsCount(): int
    {
        $key = static::class . ":" . $this->getRecord()->id;
        if (array_key_exists($key, self::$preloadedCommentsCount)) {
            return self::$preloadedCommentsCount[$key];
        }

        return (new Comments())->getCommentsCountByTarget($this);
    }

    public function getLastComments(int $count): \Traversable
    {
        return (new Comments())->getLastCommentsByTarget($this, $count);
    }

    public function getLikesCount(): int
    {
        $key = static::class . ":" . $this->getRecord()->id;
        if (array_key_exists($key, self::$preloadedLikesCount)) {
            return self::$preloadedLikesCount[$key];
        }

        return DB::i()->getContext()->table("likes")->where([
            "model"  => static::class,
            "target" => $this->getRecord()->id,
        ])->count("DISTINCT origin");
    }

    public function getLikers(int $page = 1, ?int $perPage = null): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;

        $sel = DB::i()->getContext()->table("likes")->where([
            "model"  => static::class,
            "target" => $this->getRecord()->id,
        ])->page($page, $perPage);

        foreach ($sel as $like) {
            $user = (new Users())->get($like->origin);
            if ($user->isPrivateLikes()) {
                $user = (new Users())->get((int) OPENVK_ROOT_CONF["openvk"]["preferences"]["wall"]["anonymousPosting"]["account"]);
            }

            yield $user;
        }
    }

    public function isAccessKeyProvided(): bool
    {
        return $this->accessKeyProvided;
    }

    public function setAccessKeyProvided(bool $provided = true): static
    {
        $this->accessKeyProvided = $provided;
        return $this;
    }

    public function isValidAccessKey(?string $access_key): bool
    {
        $realKey = $this->getAccessKey();
        if ($access_key === null || $access_key === "" || $realKey === null || $realKey === "") {
            return false;
        }

        return hash_equals((string) $realKey, (string) $access_key);
    }

    public function getAccessKey(): ?string
    {
        return $this->getRecord()->access_key;
    }

    public function checkAccessKey(?string $access_key): bool
    {
        if ($this->isValidAccessKey($access_key)) {
            $this->setAccessKeyProvided(true);
            return true;
        }

        return !$this->isPrivate();
    }

    public function isPrivate(): bool
    {
        return $this->hasColumn("unlisted") ? (bool) $this->getRecord()->unlisted : false;
    }

    public function isUnlisted(): bool
    {
        return (bool) $this->getRecord()->unlisted;
    }

    public function isAnonymous(): bool
    {
        return $this->hasColumn("anonymous") ? (bool) $this->getRecord()->anonymous : false;
    }

    public function makeNotUnlisted(): void
    {
        $this->stateChanges("unlisted", 0);
        $this->stateChanges("context_unlisted", 0);
    }

    public function toggleLike(User $user): bool
    {
        $id = $this->getRecord()->id;
        unset(
            self::$preloadedLikesCount[static::class . ":" . $id],
            self::$preloadedUserLikes[static::class . ":" . $id . ":" . $user->getId()]
        );

        $searchData = [
            "origin" => $user->getId(),
            "model"  => static::class,
            "target" => $id,
        ];

        if (DB::i()->getContext()->table("likes")->where($searchData)->count("*") > 0) {
            DB::i()->getContext()->table("likes")->where($searchData)->delete();
            return false;
        }

        DB::i()->getContext()->table("likes")->insert($searchData);
        return true;
    }

    public function setLike(bool $liked, User $user): void
    {
        $id = $this->getRecord()->id;
        unset(
            self::$preloadedLikesCount[static::class . ":" . $id],
            self::$preloadedUserLikes[static::class . ":" . $id . ":" . $user->getId()]
        );

        $searchData = [
            "origin" => $user->getId(),
            "model"  => static::class,
            "target" => $id,
        ];

        if ($liked) {
            if (!$this->hasLikeFrom($user)) {
                DB::i()->getContext()->table("likes")->insert($searchData);
            }
        } else {
            if ($this->hasLikeFrom($user)) {
                DB::i()->getContext()->table("likes")->where($searchData)->delete();
            }
        }
    }

    public function hasLikeFrom(User $user): bool
    {
        $id = $this->getRecord()->id;
        $key = static::class . ":" . $id . ":" . $user->getId();
        if (array_key_exists($key, self::$preloadedUserLikes)) {
            return self::$preloadedUserLikes[$key];
        }

        $searchData = [
            "origin" => $user->getId(),
            "model"  => static::class,
            "target" => $id,
        ];

        return DB::i()->getContext()->table("likes")->where($searchData)->count("*") > 0;
    }

    public function setVirtual_Id(int $id): void
    {
        throw new ISE("Setting virtual id manually is forbidden");
    }

    public function save(?bool $log = false): void
    {
        $vref = $this->upperNodeReferenceColumnName;

        $vid  = $this->getRecord()->{$vref} ?? $this->changes[$vref];
        if (!$vid) {
            throw new ISE("Can't presist post due to inability to calculate it's $vref post count. Have you set it?");
        }

        $pCount = $this->getTable()->where($vref, $vid)->count();
        if (is_null($this->getRecord())) {
            # lol allow ppl to taint created value
            if (!isset($this->changes["created"])) {
                $this->stateChanges("created", time());
            }

            if ($this->hasVirtualIdColumns === true) {
                $this->stateChanges("virtual_id", $pCount + 1);
            }

            if ($this->hasContext()) {
                $vid_contextual = $this->getContextId();
                $vCount = $this->getTable()->where("context_id", $vid_contextual)->count();

                if ($this->hasVirtualIdColumns === true) {
                    $this->stateChanges("context_vid", $vCount + 1);
                }
            }
        } /*else {
            $this->stateChanges("edited", time());
        }*/

        parent::save($log);
    }

    public function setContext($club, bool $is_admin = false): void
    {
        $this->stateChanges("context_id", $club->getRealId());

        if ($is_admin) {
            $this->stateChanges("context_admin", 1);
        }

        if ($this->isUnlisted()) {
            $this->stateChanges("context_unlisted", 1);
        }
    }

    public function getContextId(): int
    {
        if (!$this->getRecord()) {
            return (int) ($this->changes["context_id"] ?? 0);
        }

        return (int) $this->getRecord()->context_id;
    }

    public function hasContext(): bool
    {
        if (!$this->containsContextColumns) {
            return false;
        }

        return !empty($this->getRecord()?->context_id) || !empty($this->changes["context_id"]);
    }

    public function isCommentsClosed(): bool
    {
        if (!$this->hasColumn("comment_status")) {
            return false;
        }

        return ((int) $this->getRecord()->comment_status) != Postable::COMMENTABLE_EVERYBODY;
    }

    // TODO: $forFriendOnly
    public function setCommentPrivacy(bool $open, bool $forFriendOnly = false): void
    {
        if ($open == true) {
            $this->setComment_status(0);
        } else {
            $this->setComment_status(2);
        }
    }

    public function canCloseComments(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $this->canBeModifiedBy($user);
    }

    public function canBeCommentedBy(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        $interactionOwner = $this->getInteractionOwner();
        if ($interactionOwner && $interactionOwner->isReadOnlyFor($user)) {
            return false;
        }

        if (method_exists($this, "isPrivate") && $this->isPrivate()) {
            return false;
        }

        if (!$this->hasColumn("comment_status")) {
            return true;
        }

        $can = (int) $this->getRecord()->comment_status;

        if ($can == Postable::COMMENTABLE_EVERYBODY) {
            return true;
        }

        if ($can == Postable::COMMENTABLE_FRIENDS) {
            $owner = $this->getOwner();

            if ($owner->getRealId() > 0) {
                return $user->isFriendsWith($owner);
            }

            return true;
        }

        if ($can == Postable::COMMENTABLE_ONLY_ME) {
            if ($this->getOwner()->getRealId() > 0) {
                return $this->getOwner()->getRealId() == $user->getRealId();
            }

            return $this->getOwner()->canBeModifiedBy($user);
        }

        return false;
    }

    public function canBeInteractedWith(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        $interactionOwner = $this->getInteractionOwner();

        return !($interactionOwner && $interactionOwner->isReadOnlyFor($user));
    }

    public function getAttachmentString(): string
    {
        return $this->shortName . $this->getPrettyIdWithKey();
    }
}
