<?php

declare(strict_types=1);

namespace openvk\Web\Models\Repositories;

use openvk\Web\Models\Entities\Post;
use openvk\Web\Models\Entities\User;
use openvk\Web\Models\Search\Feed;
use Nette\Database\Table\{ActiveRow, Selection};
use Chandler\Database\DatabaseConnection;
use openvk\Web\Util\GeoBlock;

class Posts
{
    /* aggressive sql caching */
    private static $cache = [];
    private static array $pinnedCache = [];

    private $context;
    private $posts;

    public function __construct()
    {
        $this->context = DatabaseConnection::i()->getContext();
        $this->posts   = $this->context->table("posts");
    }

    private function toPost(?ActiveRow $ar): ?Post
    {
        return is_null($ar) ? null : new Post($ar);
    }

    public function get(int $id): ?Post
    {
        return self::$cache[$id] ??= $this->toPost($this->posts->get($id));
    }

    public function getPinnedPost(int $user): ?Post
    {
        if (!array_key_exists($user, self::$pinnedCache)) {
            $post = (clone $this->posts)->where([
                "wall"     => $user,
                "pinned"   => true,
                "deleted"  => false,
                "archived" => false,
            ])->fetch();

            $entity = $this->toPost($post);
            self::$pinnedCache[$user] = $entity !== null && GeoBlock::i()->isBlocked($entity) ? null : $entity;
        }

        return self::$pinnedCache[$user];
    }

    public function getPostsFromUsersWall(int $user, int $page = 1, ?int $perPage = null, ?int $offset = null): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;
        $offset ??= $perPage * ($page - 1);

        $pinPost = $this->getPinnedPost($user);
        if (is_null($offset) || $offset == 0) {
            if (!is_null($pinPost)) {
                if ($page === 1) {
                    $perPage--;

                    yield $pinPost;
                } else {
                    $offset--;
                }
            }
        } elseif (!is_null($offset) && $pinPost) {
            $offset--;
        }

        $sel = $this->posts->where([
            "wall"      => $user,
            "pinned"    => false,
            "deleted"   => false,
            "suggested" => 0,
            "archived"  => false,
        ])->order("created DESC")->limit($perPage, $offset);

        foreach ($sel as $post) {
            $entity = new Post($post);
            if (GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            yield $entity;
        }
    }

    public function getOwnersPostsFromWall(int $user, int $page = 1, ?int $perPage = null, ?int $offset = null): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;
        $offset ??= $perPage * ($page - 1);

        $sel = $this->posts->where([
            "wall"      => $user,
            "deleted"   => false,
            "suggested" => 0,
            "archived"  => false,
        ]);

        if ($user > 0) {
            $sel->where("owner", $user);
        } else {
            $sel->where("flags !=", 0);
        }

        $sel->order("created DESC")->limit($perPage, $offset);

        foreach ($sel as $post) {
            $entity = new Post($post);
            if (GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            yield $entity;
        }
    }

    public function getOthersPostsFromWall(int $user, int $page = 1, ?int $perPage = null, ?int $offset = null): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;
        $offset ??= $perPage * ($page - 1);

        $sel = $this->posts->where([
            "wall"      => $user,
            "deleted"   => false,
            "suggested" => 0,
            "archived"  => false,
        ]);

        if ($user > 0) {
            $sel->where("owner !=", $user);
        } else {
            $sel->where("flags", 0);
        }

        $sel->order("created DESC")->limit($perPage, $offset);

        foreach ($sel as $post) {
            $entity = new Post($post);
            if (GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            yield $entity;
        }
    }

    public function getPostsByHashtag(string $hashtag, int $page = 1, ?int $perPage = null): \Traversable
    {
        $hashtag = "#$hashtag";
        $sel = $this->posts
                    ->where("MATCH (content) AGAINST (? IN BOOLEAN MODE)", "+$hashtag")
                    ->where(Feed::hasUnbannedPostAuthor())
                    ->where("deleted", 0)
                    ->where("archived", 0)
                    ->order("created DESC")
                    ->where("suggested", 0)
                    ->page($page, $perPage ?? OPENVK_DEFAULT_PER_PAGE);

        foreach ($sel as $post) {
            $entity = new Post($post);
            if (GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            yield $entity;
        }
    }

    public function getPostCountByHashtag(string $hashtag): int
    {
        $hashtag = "#$hashtag";
        $sel = $this->posts
                    ->where("content LIKE ?", "%$hashtag%")
                    ->where(Feed::hasUnbannedPostAuthor())
                    ->where("deleted", 0)
                    ->where("archived", 0)
                    ->where("suggested", 0);

        return sizeof($sel);
    }

    public function getPostById(int $wall, int $post, bool $forceSuggestion = false): ?Post
    {
        $post = $this->posts->where(['wall' => $wall, 'virtual_id' => $post]);

        if (!$forceSuggestion) {
            $post->where("suggested", 0);
        }

        $post = $post->fetch();

        if (!is_null($post)) {
            return new Post($post);
        } else {
            return null;
        }

    }

    public function find(string $query = "", array $params = [], array $order = ['type' => 'id', 'invert' => false]): Util\EntityStream
    {
        $result = $this->posts->where("deleted", 0)->where("suggested", 0)->where("archived", 0);
        if ($query !== "") {
            $result->where("MATCH (content) AGAINST (? IN NATURAL LANGUAGE MODE)", $query);
        }

        $order_str = 'id';

        switch ($order['type']) {
            case 'id':
                $order_str = 'created ' . ($order['invert'] ? 'ASC' : 'DESC');
                break;
        }

        foreach ($params as $paramName => $paramValue) {
            if (is_null($paramValue) || $paramValue == '') {
                continue;
            }

            switch ($paramName) {
                case "before":
                    $result->where("created < ?", $paramValue);
                    break;
                case "after":
                    $result->where("created > ?", $paramValue);
                    break;
                    /*case 'die_in_agony':
                        $result->where("nsfw", 1);
                        break;
                    case 'ads':
                        $result->where("ad", 1);
                        break;*/
                    # БУДЬ МАКСИМАЛЬНО АККУРАТЕН С ДАННЫМ ПАРАМЕТРОМ
                case 'from_me':
                    $result->where("owner", $paramValue);
                    break;
                case 'wall_id':
                    $result->where("wall", $paramValue);
                    break;
                case "ignore_private":
                    if (!$paramValue) {
                        break;
                    }

                    # Only public walls with existing owners (search must not 500 on deleted entities)
                    $openUsers = $this->context->table("profiles")
                        ->select("id")
                        ->where(["deleted" => 0, "profile_type" => 0]);
                    $publicGroups = $this->context->table("groups")
                        ->select("id")
                        ->where("hide_from_global_feed", 0);
                    $result->where(
                        "(wall > 0 AND wall IN (?)) OR (wall < 0 AND (-wall) IN (?))",
                        $openUsers,
                        $publicGroups
                    );
                    $result->where(
                        "owner IN (?)",
                        $this->context->table("profiles")->select("id")->where("deleted", 0)
                    );
                    break;
            }
        }

        if ($order_str) {
            $result->order($order_str);
        }

        GeoBlock::i()->excludeEntity($result, "posts", "post");
        GeoBlock::i()->excludeOwner($result, "posts.wall");
        GeoBlock::i()->excludeOwner($result, "posts.owner");

        return new Util\EntityStream("Post", $result);
    }

    public function getPostCountOnUserWall(int $user): int
    {
        return sizeof($this->posts->where(["wall" => $user, "deleted" => 0, "suggested" => 0, "archived" => 0]));
    }

    public function getOwnersCountOnUserWall(int $user): int
    {
        if ($user > 0) {
            return sizeof($this->posts->where(["wall" => $user, "deleted" => 0, "archived" => 0, "owner" => $user]));
        } else {
            return sizeof($this->posts->where(["wall" => $user, "deleted" => 0, "archived" => 0, "suggested" => 0])->where("flags !=", 0));
        }
    }

    public function getOthersCountOnUserWall(int $user): int
    {
        if ($user > 0) {
            return sizeof($this->posts->where(["wall" => $user, "deleted" => 0, "archived" => 0])->where("owner !=", $user));
        } else {
            return sizeof($this->posts->where(["wall" => $user, "deleted" => 0, "archived" => 0, "suggested" => 0])->where("flags", 0));
        }
    }

    private function applyYearFilter(Selection $selection, ?int $year): Selection
    {
        if (!is_null($year)) {
            $selection->where("created >= ? AND created < ?", mktime(0, 0, 0, 1, 1, $year), mktime(0, 0, 0, 1, 1, $year + 1));
        }

        return $selection;
    }

    public function getPostYearsOnWall(int $user): array
    {
        $years = [];
        $posts = (clone $this->posts)->select("created")->where([
            "wall"      => $user,
            "deleted"   => false,
            "suggested" => 0,
        ]);

        foreach ($posts as $post) {
            $years[(int) date("Y", $post->created)] = true;
        }

        $years = array_keys($years);
        rsort($years, SORT_NUMERIC);

        return $years;
    }

    public function getArchivedPostsFromWall(int $user, int $page = 1, ?int $perPage = null, ?int $offset = null, ?int $year = null): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;
        $offset ??= $perPage * ($page - 1);

        $sel = (clone $this->posts)->where([
            "wall"      => $user,
            "deleted"   => false,
            "suggested" => 0,
            "archived"  => true,
        ]);
        $this->applyYearFilter($sel, $year)->order("created DESC")->limit($perPage, $offset);

        foreach ($sel as $post) {
            $entity = new Post($post);
            if (GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            yield $entity;
        }
    }

    public function getArchivedCountOnUserWall(int $user, ?int $year = null): int
    {
        $posts = (clone $this->posts)->where(["wall" => $user, "deleted" => 0, "archived" => 1, "suggested" => 0]);

        return $this->applyYearFilter($posts, $year)->count();
    }

    public function setArchivedOnWall(int $user, bool $archived, ?int $year = null): int
    {
        $posts = (clone $this->posts)->where([
            "wall"      => $user,
            "deleted"   => false,
            "suggested" => 0,
        ]);
        $this->applyYearFilter($posts, $year);

        $changes = ["archived" => $archived];
        if ($archived) {
            $changes["pinned"] = false;
        }

        return $posts->update($changes);
    }

    public function getSuggestedPosts(int $club, int $page = 1, ?int $perPage = null, ?int $offset = null): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;
        $offset ??= $perPage * ($page - 1);

        $sel = $this->posts
                    ->where("deleted", 0)
                    ->where("wall", $club * -1)
                    ->order("created DESC")
                    ->where("suggested", 1)
                    ->limit($perPage, $offset);

        foreach ($sel as $post) {
            $entity = new Post($post);
            if (GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            yield $entity;
        }
    }

    public function getSuggestedPostsCount(int $club)
    {
        return sizeof($this->posts->where(["wall" => $club * -1, "deleted" => 0, "suggested" => 1]));
    }

    public function getSuggestedPostsByUser(int $club, int $user, int $page = 1, ?int $perPage = null, ?int $offset = null): \Traversable
    {
        $perPage ??= OPENVK_DEFAULT_PER_PAGE;
        $offset ??= $perPage * ($page - 1);

        $sel = $this->posts
                    ->where("deleted", 0)
                    ->where("wall", $club * -1)
                    ->where("owner", $user)
                    ->order("created DESC")
                    ->where("suggested", 1)
                    ->limit($perPage, $offset);

        foreach ($sel as $post) {
            $entity = new Post($post);
            if (GeoBlock::i()->isBlocked($entity)) {
                continue;
            }

            yield $entity;
        }
    }

    public function getSuggestedPostsCountByUser(int $club, int $user): int
    {
        return sizeof($this->posts->where(["wall" => $club * -1, "deleted" => 0, "suggested" => 1, "owner" => $user]));
    }

    public function getCount(): int
    {
        return (clone $this->posts)->count('*');
    }
}
