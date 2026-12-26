<?php

declare(strict_types=1);

namespace openvk\Web\Models\Entities\Notifications;

use openvk\Web\Models\RowModel;
use openvk\Web\Models\Entities\{User};
use openvk\Web\Util\DateTime;
use openvk\Web\Util\NotificationBroker;
use openvk\Web\Models\ModelCodes;

class Notification
{
    private $recipient;
    public $originModel;
    public $targetModel;
    public $time;
    public $data;

    protected $actionCode = null;
    protected $threshold  = -1;

    public function __construct(User $recipient, $originModel, $targetModel, ?int $time = null, string $data = "")
    {
        $this->recipient   = $recipient;
        $this->originModel = $originModel;
        $this->targetModel = $targetModel;
        $this->time        = $time ?? time();
        $this->data        = $data;
    }

    private function encodeType(object $model): int
    {
        return (int) ModelCodes::get()[get_class($model)];
    }

    public function reverseModelOrder(): bool
    {
        return false;
    }

    public function getActionCode(): int
    {
        return $this->actionCode;
    }

    public function setActionCode(int $code): void
    {
        $this->actionCode ??= $code;
    }

    public function getTemplatePath(): string
    {
        return implode("_", [
            "./../components/notifications/$this->actionCode/",
            $this->encodeType($this->originModel),
            $this->encodeType($this->targetModel),
            ".latte",
        ]);
    }

    public function getRecipient(): User
    {
        return $this->recipient;
    }

    public function getModel(int $index): ?RowModel
    {
        switch ($index) {
            case 0:
                return $this->originModel;
            case 1:
                return $this->targetModel;
            default:
                return null;
        }
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function getDateTime(): DateTime
    {
        return new DateTime($this->time);
    }

    public function emit(): bool
    {
        if (!($e = eventdb())) {
            return false;
        }

        $data = [
            "recipient"         => $this->recipient->getId(),
            "originModelType"   => $this->encodeType($this->originModel),
            "originModelId"     => $this->originModel->getId(),
            "targetModelType"   => $this->encodeType($this->targetModel),
            "targetModelId"     => $this->targetModel->getId(),
            "actionCode"        => $this->actionCode,
            "additionalPayload" => $this->data,
            "timestamp"         => $this->time,
        ];

        $edb = $e->getConnection();
        if ($this->threshold !== -1) {
            # Event is thersholded, check if there is similar event
            $query = <<<'QUERY'
                                SELECT * FROM `notifications` WHERE `recipientType`=0 AND `recipientId`=? AND `originModelType`=? AND `originModelId`=? AND `targetModelType`=? AND `targetModelId`=? AND `modelAction`=? AND `timestamp` > (? - ?)
                QUERY;
            $thresholdData = $data;
            unset($thresholdData["additionalPayload"]);
            $result = $edb->query($query, ...array_merge(array_values($thresholdData), [ $this->threshold ]));
            if ($result->getRowCount() > 0) {
                return false;
            }
        }

        $edb->query("INSERT INTO notifications VALUES (0, ?, ?, ?, ?, ?, ?, ?, ?)", ...array_values($data));


        try {
            $broker = NotificationBroker::i();
            $broker->push($this->recipient->getId(), [
                'class' => str_replace("\\", ".", get_class($this)),
                'data'  => $data,
            ]);
        } catch (\Exception $e) {
            error_log("NotificationBroker failure in emit(): " . $e->getMessage());
        }

        return true;
    }

    private function buildCommentFeedback(): object
    {
        if ($this->getModel(0) instanceof \openvk\Web\Models\Entities\Comment) {
            return $this->getModel(0)->toNotifApiStructWithoutParent();
        }

        $from = $this->getActionCode() === 4 ? $this->getModel(0) : $this->getModel(1);
        $res  = (object) [
            "id"       => 0,
            "from_id"  => $from ? $from->getId() : 0,
            "date"     => $this->getDateTime()->timestamp(),
            "text"     => $this->getData(),
        ];

        if ($this->getModel(0) && method_exists($this->getModel(0), "getOwner")) {
            $res->owner_id = $this->getModel(0)->getOwner()->getId();
        }

        return $res;
    }

    private function buildCopyFeedback(): object
    {
        $from = $this->getModel(1);
        $payload = json_decode($this->getData(), true);
        $payload = is_array($payload) ? $payload : [];

        return (object) [
            "id"       => $payload["id"] ?? 0,
            "to_id"    => $payload["owner_id"] ?? 0,
            "from_id"  => $from ? $from->getId() : 0,
            "date"     => $this->getDateTime()->timestamp(),
            "text"     => $payload["text"] ?? ($this->getData() ?: $this->getModel(0)?->getText(false) ?: ""),
        ];
    }

    public function getVkApiInfo()
    {
        $origin_m = $this->encodeType($this->originModel);
        $target_m = $this->encodeType($this->targetModel);

        $info = [
            "type"     => "",
            "parent"   => null,
            "feedback" => null,
        ];

        switch ($this->getActionCode()) {
            case 0:
                $info["type"]     = $origin_m === 6 ? "like_comment" : "like_post";
                $info["parent"]   = $this->getModel(0)->toNotifApiStruct();
                $info["feedback"] = $this->toFeedbackStruct();
                break;
            case 1:
                $info["type"]     = "copy_post";
                $info["parent"]   = $this->getModel(0)->toNotifApiStruct();
                $info["feedback"] = $this->buildCopyFeedback();
                break;
            case 2:
                $commentTarget = $origin_m === 6 ? $target_m : $origin_m;
                switch ($commentTarget) {
                    case 19:
                        $info["type"] = "comment_video";
                        $info["parent"] = $origin_m === 6
                            ? $this->getModel(1)->toNotifApiStruct()
                            : $this->getModel(0)->toNotifApiStruct();
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                    case 13:
                        $info["type"] = "comment_photo";
                        $info["parent"] = $origin_m === 6
                            ? $this->getModel(1)->toNotifApiStruct()
                            : $this->getModel(0)->toNotifApiStruct();
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                    case 10:
                        $info["type"] = "comment_note";
                        $info["parent"] = $origin_m === 6
                            ? $this->getModel(1)->toVkApiStruct()
                            : $this->getModel(0)->toVkApiStruct();
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                    case 14:
                        $info["type"] = "comment_post";
                        $info["parent"] = $origin_m === 6
                            ? $this->getModel(1)->toNotifApiStruct()
                            : $this->getModel(0)->toNotifApiStruct();
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                        # unused (users don't have topics bruh)
                    case 21:
                        $info["type"] = "comment_topic";
                        $info["parent"] = $origin_m === 6
                            ? $this->getModel(1)->toVkApiStruct(0, 90)
                            : $this->getModel(0)->toVkApiStruct(0, 90);
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                    default:
                        $info["type"] = "comment_unknown";
                        break;
                }

                break;
            case 3:
                $info["type"] = "wall";
                $info["feedback"] = $this->getModel(0)->toNotifApiStruct();
                break;
            case 4:
                if ($origin_m === 6) {
                    switch ($target_m) {
                        case 14:
                            $info["type"] = "mention_comments";
                            $info["parent"] = $this->getModel(1)->toNotifApiStruct();
                            $info["feedback"] = $this->buildCommentFeedback();
                            break 2;
                        case 19:
                            $info["type"] = "mention_comment_video";
                            $info["parent"] = $this->getModel(1)->toNotifApiStruct();
                            $info["feedback"] = $this->buildCommentFeedback();
                            break 2;
                        case 13:
                            $info["type"] = "mention_comment_photo";
                            $info["parent"] = $this->getModel(1)->toNotifApiStruct();
                            $info["feedback"] = $this->buildCommentFeedback();
                            break 2;
                        case 10:
                            $info["type"] = "mention_comment_note";
                            $info["parent"] = $this->getModel(1)->toVkApiStruct();
                            $info["feedback"] = $this->buildCommentFeedback();
                            break 2;
                        case 21:
                            $info["type"] = "mention_comments";
                            $info["parent"] = $this->getModel(1)->toVkApiStruct(0, 90);
                            $info["feedback"] = $this->buildCommentFeedback();
                            break 2;
                    }
                }

                switch ($target_m) {
                    case 14:
                        $info["type"] = "mention";
                        $info["feedback"] = $this->getModel(1)->toNotifApiStruct();
                        break;
                    case 19:
                        $info["type"]   = "mention_comment_video";
                        $info["parent"] = $this->getModel(1)->toNotifApiStruct();
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                    case 13:
                        $info["type"] = "mention_comment_photo";
                        $info["parent"] = $this->getModel(1)->toNotifApiStruct();
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                        # unstandart
                    case 10:
                        $info["type"] = "mention_comment_note";
                        $info["parent"] = $this->getModel(1)->toVkApiStruct();
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                    case 21:
                        $info["type"] = "mention_comments";
                        $info["feedback"] = $this->buildCommentFeedback();
                        break;
                    default:
                        $info["type"] = "mention_comment_unknown";
                        break;
                }
                break;
            case 5:
                $info["type"]   = "make_you_admin";
                $info["parent"] = $this->getModel(0)->toVkApiStruct($this->getModel(1));
                $info["feedback"] = $this->getModel(1)->toVkApiStruct();
                break;
            case 6:
                $info["type"] = "wall_publish";
                $info["feedback"] = $this->getModel(0)->toNotifApiStruct();
                break;
                # В вк не было такого уведомления, так что unstandart
            case 7:
                $info["type"] = "new_posts_in_club";
                $info["feedback"] = $this->getModel(1)->toVkApiStruct($this->getModel(0));
                break;
            case 8:
                switch ($this->encodeType($this->getModel(0)->getTarget())) {
                    case 14:
                        $info["type"] = "reply_comment";
                        break;
                    case 13:
                        $info["type"] = "reply_comment_photo";
                        break;
                    case 19:
                        $info["type"] = "reply_comment_video";
                        break;
                    default:
                        $info["type"] = "reply_comment_unknown";
                        break;
                }
                $info["parent"] = $this->getModel(0)->getReplyToComment()->toNotifApiStruct();
                $info["feedback"] = $this->getModel(0)->toNotifApiStructWithoutParent();
                break;
            # В вк при передаче подарков приходит сообщение, а не уведомление, так что unstandart
            case 9601:
                $info["type"]   = "sent_gift";
                $info["parent"] = $this->getModel(1)->toVkApiStruct($this->getModel(1));
                break;
            case 9602:
                $info["type"] = "voices_transfer";
                $info["parent"] = $this->getModel(1)->toVkApiStruct($this->getModel(1));
                $info["parent"]->count = (int) preg_replace('/\s.*$/', '', (string) $this->getData());
                $info["feedback"] = (object) [
                    "text" => preg_replace('/^\d+\s+/', '', (string) $this->getData()),
                    "from_id" => $this->getModel(1)?->getId() ?? 0,
                ];
                break;
            case 9603:
                $info["type"] = "up_rating";
                $info["parent"] = $this->getModel(1)->toVkApiStruct($this->getModel(1));
                $info["parent"]->count = (int) preg_replace('/\s.*$/', '', (string) $this->getData());
                $info["feedback"] = (object) [
                    "text" => preg_replace('/^\d+\s+/', '', (string) $this->getData()),
                    "from_id" => $this->getModel(1)?->getId() ?? 0,
                ];
                break;
            default:
                $info["type"] = null;
                break;
        }

        return $info;
    }

    public function toVkApiStruct()
    {
        $res = (object) [];

        $info = $this->getVkApiInfo();
        $res->type     = $info["type"];
        $res->date     = $this->getDateTime()->timestamp();
        $res->parent   = $info["parent"];
        $res->feedback = $info["feedback"];
        $res->reply    = null; # Ответы на комментарии не реализованы
        return $res;
    }

    public function toFeedbackStruct()
    {
        return (object) [];
    }
}
