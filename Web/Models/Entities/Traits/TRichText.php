<?php

declare(strict_types=1);

namespace openvk\Web\Models\Entities\Traits;

use openvk\Web\Models\Repositories\{Users, Clubs};
use Wkhooy\ObsceneCensorRus;

trait TRichText
{
    private ?string $_rtRawHtml = null;
    private ?string $_rtCachedHtml = null;
    private ?string $_rtRawPlain = null;
    private ?string $_rtCachedPlain = null;

    private function formatEmojis(string $text): string
    {
        $contentColumn = property_exists($this, "overrideContentColumn") ? $this->overrideContentColumn : "content";
        if (iconv_strlen($this->getRecord()->{$contentColumn}) > OPENVK_ROOT_CONF["openvk"]["preferences"]["wall"]["postSizes"]["emojiProcessingLimit"]) {
            return $text;
        }

        if (!preg_match('/[\x{2000}-\x{32FF}\x{FE00}-\x{FE0F}\x{1F000}-\x{1FFFF}]/u', $text)) {
            return $text;
        }

        $emojis   = \Emoji\detect_emoji($text);
        $replaced = []; # OVK-113
        foreach ($emojis as $emoji) {
            $point = strtoupper(bin2hex(mb_convert_encoding($emoji["emoji"], 'UTF-16BE', 'UTF-8')));
            if (in_array($point, $replaced)) {
                continue;
            } else {
                $replaced[] = $point;
            }

            $image = "<div class='emoji emoji_$point'>$emoji[emoji]</div>";

            $text = str_replace($emoji["emoji"], $image, $text);
        }

        return $text;
    }

    private function formatLinks(string &$text): string
    {
        $text = htmlentities($text);

        return preg_replace_callback(
            "%(([A-z]++):\/\/(\S*?\.\S*?))([\s)\[\]{},\"\'<]|\.\s|$)%",
            (function (array $matches): string {
                $isSameDomain = str_replace("www.", "", explode("/", $matches[3], 2)[0]) == str_replace("www.", "", $_SERVER["SERVER_NAME"]);
                if (!$isSameDomain) {
                    $href = rawurlencode(html_entity_decode($matches[1]));
                    $href = str_replace("%26amp%3B", "%26", $href);
                    $href = 'away.php?to=' . $href;
                } else {
                    $domainNPath = explode("/", $matches[3], 2);
                    $href = end($domainNPath);
                }
                $link = str_replace("\r", "", $matches[1]); // clears caret return that triggered <br> to be spawned
                $rel  = $this->isAd() ? "sponsored" : "ugc";

                $terminator = htmlentities($matches[4]);

                return "<a href='/$href' rel='$rel' target='_blank'>$link</a>$terminator";
            }),
            $text
        );
    }

    private function removeZalgo(string $text): string
    {
        return preg_replace("%\p{M}{3,}%Xu", "", $text);
    }

    public function resolveMentions(array $skipUsers = []): \Traversable
    {
        $contentColumn = property_exists($this, "overrideContentColumn") ? $this->overrideContentColumn : "content";
        $text = $this->getRecord()->{$contentColumn};
        $text = preg_replace("%@([A-Za-z0-9]++) \(((?:[\p{L&}\p{Lo} 0-9]\p{Mn}?)++)\)%Xu", "[$1|$2]", $text);
        $text = preg_replace("%\*([A-Za-z0-9]++) \(((?:[\p{L&}\p{Lo} 0-9]\p{Mn}?)++)\)%Xu", "[$1|$2]", $text);
        $text = preg_replace("%([\n\r\s]|^)(@([A-Za-z0-9]++))%Xu", "$1[$3|@$3]", $text);

        $resolvedUsers = $skipUsers;
        $resolvedClubs = [];
        preg_match_all("%\[([A-Za-z0-9]++)\|((?:[\p{L&}\p{Lo} 0-9@]\p{Mn}?)++)\]%Xu", $text, $links, PREG_PATTERN_ORDER);
        foreach ($links[1] as $link) {
            if (preg_match("%^id([0-9]++)$%", $link, $match)) {
                $uid = (int) $match[1];
                if (in_array($uid, $resolvedUsers)) {
                    continue;
                }

                $resolvedUsers[] = $uid;
                $maybeUser = (new Users())->get($uid);
                if ($maybeUser) {
                    yield $maybeUser;
                }
            } elseif (preg_match("%^(?:club|public|event)([0-9]++)$%", $link, $match)) {
                $cid = (int) $match[1];
                if (in_array($cid, $resolvedClubs)) {
                    continue;
                }

                $resolvedClubs[] = $cid;
                $maybeClub = (new Clubs())->get($cid);
                if ($maybeClub) {
                    yield $maybeClub;
                }
            } else {
                $maybeUser = (new Users())->getByShortURL($link);
                if ($maybeUser) {
                    $uid = $maybeUser->getId();
                    if (in_array($uid, $resolvedUsers)) {
                        continue;
                    } else {
                        $resolvedUsers[] = $uid;
                    }

                    yield $maybeUser;
                    continue;
                }

                $maybeClub = (new Clubs())->getByShortURL($link);
                if ($maybeClub) {
                    $cid = $maybeClub->getId();
                    if (in_array($cid, $resolvedClubs)) {
                        continue;
                    } else {
                        $resolvedClubs[] = $cid;
                    }

                    yield $maybeClub;
                }
            }
        }
    }

    public function getText(bool $html = true): string
    {
        $contentColumn = property_exists($this, "overrideContentColumn") ? $this->overrideContentColumn : "content";
        $raw = (string) $this->getRecord()->{$contentColumn};

        if ($html) {
            if ($this->_rtRawHtml === $raw && $this->_rtCachedHtml !== null) {
                return $this->_rtCachedHtml;
            }
        } else {
            if ($this->_rtRawPlain === $raw && $this->_rtCachedPlain !== null) {
                return $this->_rtCachedPlain;
            }
        }

        $text = htmlspecialchars($raw, ENT_DISALLOWED | ENT_XHTML);
        $proc = iconv_strlen($raw) <= OPENVK_ROOT_CONF["openvk"]["preferences"]["wall"]["postSizes"]["processingLimit"];
        if ($html) {
            if ($proc) {
                $text = $this->formatLinks($text);
                // Mentions: @user, @user (name), [id1|name]
                $text = preg_replace("%@([A-Za-z0-9]++) \(((?:[\p{L&}\p{Lo} 0-9]\p{Mn}?)++)\)%Xu", "[$1|$2]", $text);
                $text = preg_replace("%\*([A-Za-z0-9]++) \(((?:[\p{L&}\p{Lo} 0-9]\p{Mn}?)++)\)%Xu", "[$1|$2]", $text);
                $text = preg_replace("%([\n\r\s]|^)(@([A-Za-z0-9]++))%Xu", "$1[$3|@$3]", $text);
                $text = preg_replace("%\[([A-Za-z0-9]++)\|((?:[\p{L&}\p{Lo} 0-9\.\-\`\'@]\p{Mn}?)++)\]%Xu", "<a href='/$1'>$2</a>", $text);
                $text = preg_replace_callback("%([\n\r\s]|^)(\#([\p{L}_0-9][\p{L}_0-9\(\)\-\']+[\p{L}_0-9\(\)]|[\p{L}_0-9]{1,2}))%Xu", function ($m) {
                    $slug = rawurlencode($m[3]);

                    return "$m[1]<a href='/search?section=posts&q=%23$slug'>$m[2]</a>";
                }, $text);

                $text = $this->formatEmojis($text);
            }

            $text = $this->removeZalgo($text);
            $text = nl2br($text);
        } else {
            $text = preg_replace("%@([A-Za-z0-9]++) \(((?:[\p{L&}\p{Lo} 0-9]\p{Mn}?)++)\)%Xu", "[$1|$2]", $text);
            $text = preg_replace("%\*([A-Za-z0-9]++) \(((?:[\p{L&}\p{Lo} 0-9]\p{Mn}?)++)\)%Xu", "[$1|$2]", $text);
            $text = preg_replace("%([\n\r\s]|^)(@([A-Za-z0-9]++))%Xu", "$1[$3|@$3]", $text);
            $text = str_replace("\r\n", "\n", $text);
        }

        if (OPENVK_ROOT_CONF["openvk"]["preferences"]["wall"]["christian"]) {
            ObsceneCensorRus::filterText($text);
        }

        if ($html) {
            $this->_rtRawHtml = $raw;
            $this->_rtCachedHtml = $text;
        } else {
            $this->_rtRawPlain = $raw;
            $this->_rtCachedPlain = $text;
        }

        return $text;
    }
}
