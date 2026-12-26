<?php

declare(strict_types=1);

namespace openvk\Web\Models\Entities;

use openvk\Web\Models\Repositories\{Clubs, Comments};
use openvk\Web\Models\RowModel;
use openvk\Web\Models\Entities\{Note, Playlist};

class Comment extends Post
{
    protected $tableName = "comments";
    protected $upperNodeReferenceColumnName = "owner";

    public function getPrettyId(): string
    {
        return (string) $this->getRecord()->id;
    }

    public function getVirtualId(): int
    {
        return 0;
    }

    public function getTarget(): ?Postable
    {
        $entityClassName = $this->getRecord()->model;
        $repoClassName   = str_replace("Entities", "Repositories", $entityClassName) . "s";
        $entity          = (new $repoClassName())->get($this->getRecord()->target);

        return $entity;
    }

    public function getPageURL(): string
    {
        return '#';
    }

    /**
     * May return fake owner (group), if flags are [1, (*)]
     *
     * @param bool $honourFlags - check flags
     */
    public function getOwner(bool $honourFlags = true, bool $real = false): RowModel
    {
        if ($honourFlags && $this->isPostedOnBehalfOfGroup()) {
            if ($this->getTarget() instanceof Post) {
                return (new Clubs())->get(abs($this->getTarget()->getTargetWall()));
            }

            if ($this->getTarget() instanceof Topic) {
                return $this->getTarget()->getClub();
            }
        }

        return parent::getOwner($honourFlags, $real);
    }

    public function canBeDeletedBy(?User $user = null): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->getOwner()->getRealId() === $user->getRealId()) {
            return true;
        }

        $target = $this->getTarget();
        if ($target instanceof Post) {
            if ($target->getTargetWall() < 0) {
                return $target->getWallOwner()?->canBeModifiedBy($user) ?? false;
            }

            return $target->getTargetWall() === $user->getRealId();
        }

        return $target?->getOwner()->getRealId() === $user->getRealId() ||
               ($target instanceof Topic || $target instanceof Playlist) && $target->canBeModifiedBy($user);
    }

    public function toVkApiStruct(?User $user = null, bool $need_likes = false, bool $extended = false, ?Note $note = null): object
    {
        $res = (object) [];

        $res->id            = $this->getId();
        $res->from_id       = $this->getOwner()->getId();
        $res->date          = $this->getPublicationTime()->timestamp();
        $res->attachments   = [];
        $res->parents_stack = [];

        if (defined("VKAPI_DECL_VER_MAJOR") && VKAPI_DECL_VER_MAJOR < 5) {
            $res->cid = $this->getId();
        }

        if ($this->getReplyToId() !== null) {
            $res->reply_to_comment = $this->getReplyToId();
        }

        if (get_class($this->getTarget()) === 'openvk\Web\Models\Entities\Note') {
            $res->message       = $this->getText(false);
        } else {
            $res->text          = $this->getText(false);
        }

        if (!is_null($note)) {
            $res->uid       = $this->getOwner()->getId();
            $res->nid       = $note->getId();
            $res->oid       = $note->getOwner()->getId();
        }

        foreach ($this->getChildren() as $attachment) {
            if ($attachment->isDeleted()) {
                continue;
            }

            if ($attachment instanceof \openvk\Web\Models\Entities\Photo) {
                if (defined("VKAPI_DECL_VER_MAJOR") && VKAPI_DECL_VER_MAJOR < 4) {
                    $res->attachments[] = $attachment->toVkApiStruct($user);
                } else {
                    $res->attachments[] = [
                        'type' => 'photo',
                        'photo' => $attachment->toVkApiStruct($user),
                    ];
                }
            } elseif ($attachment instanceof \openvk\Web\Models\Entities\Video) {
                $res->attachments[] = $attachment->toVkApiStruct($user);
            } elseif ($attachment instanceof \openvk\Web\Models\Entities\Audio) {
                $res->attachments[] = [
                    'type' => 'audio',
                    'audio' => $attachment->toVkApiStruct($user),
                ];
            } elseif ($attachment instanceof \openvk\Web\Models\Entities\Document) {
                $res->attachments[] = [
                    'type' => 'doc',
                    'doc' => $attachment->toVkApiStruct($user),
                ];
            } elseif ($attachment instanceof \openvk\Web\Models\Entities\Messages\Sticker) {
                $res->attachments[] = $attachment->toApiAttachment($user);
            }
        }

        if ($need_likes) {
            $res->count      = $this->getLikesCount();
            $res->user_likes = (int) $this->hasLikeFrom($user);
            $res->can_like   = 1;
        }
        return $res;
    }

    public function getURL(): string
    {
        return $this->getTargetURL() . "#_comment" . $this->getId();
    }

    public function canBeViewedBy(?User $user = null): bool
    {
        if ($this->isDeleted() || $this->getTarget()->isDeleted()) {
            return false;
        }

        return $this->getTarget()->canBeViewedBy($user);
    }

    public function isFromPostAuthor($target = null)
    {
        if (!$target) {
            $target = $this->getTarget();
        }

        $target_owner = $target->getOwner();
        $comment_owner = $this->getOwner();

        if ($target_owner->getRealId() === $comment_owner->getRealId()) {
            return true;
        }

        # TODO: make it work with signer_id

        return false;
    }

    public function toNotifApiStruct(?int $copy_owner_id = null, ?int $copy_post_id = null)
    {
        return $this->buildNotifApiStruct(false);
    }

    public function toNotifApiStructWithoutParent(): object
    {
        return $this->buildNotifApiStruct(true);
    }

    private function buildNotifApiStruct(bool $without_parent): object
    {
        $res = (object) [];

        $res->id       = $this->getId();
        $res->owner_id = $this->getOwner()->getId();
        $res->date     = $this->getPublicationTime()->timestamp();
        $res->text     = $this->getText(false);
        if (!$without_parent) {
            switch (get_class($this->getTarget())) {
                case 'openvk\Web\Models\Entities\Post':
                    $res->post     = $this->getTarget()->toNotifApiStruct();
                    break;
                case 'openvk\Web\Models\Entities\Photo':
                    $res->photo    = $this->getTarget()->toNotifApiStruct();
                    break;
                case 'openvk\Web\Models\Entities\Video':
                    $res->video    = $this->getTarget()->toNotifApiStruct();
                    break;
                case 'openvk\Web\Models\Entities\Note':
                    $res->note     = $this->getTarget()->toVkApiStruct();
                    break;
            }
        }

        return $res;
    }

    public function hasSticker(): bool
    {
        foreach ($this->getChildren() as $attachment) {
            if ($attachment instanceof \openvk\Web\Models\Entities\Messages\Sticker) {
                return true;
            }
        }

        return false;
    }

    public function canBeEditedBy(?User $user = null): bool
    {
        if (!$user) {
            return false;
        }

        if ($this->hasSticker()) {
            return false;
        }

        return $user->getId() == $this->getOwner(false)->getId();
    }

    public function getTargetURL(): string
    {
        $target = $this->getTarget();
        $target_name = 'wall';

        if (!$target) {
            return '/404';
        }

        switch (get_class($target)) {
            case 'openvk\Web\Models\Entities\Note':
                $target_name = 'note';
                break;
            case 'openvk\Web\Models\Entities\Photo':
                $target_name = 'photo';
                break;
            case 'openvk\Web\Models\Entities\Video':
                $target_name = 'video';
                break;
            case 'openvk\Web\Models\Entities\Topic':
                $target_name = 'topic';
                break;
            case 'openvk\Web\Models\Entities\Playlist':
                $target_name = 'playlist';
                break;
        }

        return $target_name . $target->getPrettyId();
    }

    public function getReplyToId(): ?int
    {
        return $this->getRecord()->reply_to;
    }

    public function getReplyToComment(): ?Comment
    {
        return $this->getReplyToId() !== null ? (new Comments())->get($this->getReplyToId()) : null;
    }
}
