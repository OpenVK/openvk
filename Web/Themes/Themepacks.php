<?php

declare(strict_types=1);

namespace openvk\Web\Themes;

use Nette\InvalidStateException as ISE;
use Chandler\Session\Session;
use Chandler\Patterns\TSimpleSingleton;

class Themepacks implements \ArrayAccess
{
    use TSimpleSingleton;
    public const THEMPACK_ENGINE_VERSION = 1;
    public const DEFAULT_THEME_ID        = "ovk"; # блин было бы смешно если было бы Fore, потому что Лунка, а Luna это название дефолт темы винхп

    private const APCU_CACHE_KEY = "ovk_themepacks_v1";

    private $loadedThemepacks = [];

    public function __construct()
    {
        $apcuEnabled = function_exists("apcu_enabled") && apcu_enabled();
        if ($apcuEnabled) {
            $cached = apcu_fetch(self::APCU_CACHE_KEY, $hit);
            if ($hit && is_array($cached)) {
                $this->loadedThemepacks = $cached;
                return;
            }
        }

        foreach (glob(OPENVK_ROOT . "/themepacks/*", GLOB_ONLYDIR) as $themeDir) {
            try {
                $theme = Themepack::themepackFromDir($themeDir);
                $tid   = $theme->getId();
                if (isset($this->loadedThemepacks[$tid])) {
                    trigger_error("Duplicate theme $tid found at $themeDir, skipping...", E_USER_WARNING);
                } else {
                    $this->loadedThemepacks[$tid] = $theme;
                }
            } catch (\Exception $e) {
                trigger_error("Could not load theme at $themeDir. Exception: $e", E_USER_WARNING);
            }
        }

        if ($apcuEnabled) {
            apcu_store(self::APCU_CACHE_KEY, $this->loadedThemepacks, 120);
        }
    }

    private function installUnpacked(string $path): bool
    {
        try {
            $theme = Themepack::themepackFromDir($path);
            $tid   = $theme->getId();
            if (isset($this->loadedThemepacks[$tid])) {
                return false;
            }

            rename($path, OPENVK_ROOT . "/themepacks/$tid");
            $this->loadedThemepacks[$tid] = $theme;
            if (function_exists("apcu_enabled") && apcu_enabled()) {
                apcu_delete(self::APCU_CACHE_KEY);
            }
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function getThemeList(): \Traversable
    {
        foreach ($this->loadedThemepacks as $id => $theme) {
            if ($theme->isEnabled()) {
                yield $id => ($theme->getName(Session::i()->get("lang", "ru")));
            }
        }
    }

    private function getSpecialThemepacks(): array
    {
        return [new DefaultThemepack(), new OpenVKIn2019_2026Themepack(), new MobileThemepack()];
    }

    public function getThemeListOrdered(): \Traversable
    {
        $special = $this->getSpecialThemepacks();

        foreach ($special as $specialStyle) {
            if ($specialStyle->isEnabled()) {
                yield $specialStyle->getId() => $specialStyle->getName();
            }
        }

        $onTop = OPENVK_ROOT_CONF["openvk"]["preferences"]["themepacks"]["onTop"] ?? [];

        foreach ($onTop as $id) {
            $theme = $this->loadedThemepacks[$id];

            if ($theme) {
                yield $id => ($theme->getName(getLanguage()));
            }
        }

        $namesOrdered = [];

        foreach ($this->loadedThemepacks as $id => $theme) {
            $namesOrdered[] = $id;
        }

        sort($namesOrdered);

        foreach ($namesOrdered as $id) {
            $theme = $this->loadedThemepacks[$id];
            if ($theme->isEnabled() && !in_array($id, $onTop)) {
                yield $id => ($theme->getName(getLanguage()));
            }
        }
    }

    public function getAllThemes(): array
    {
        return $this->loadedThemepacks;
    }

    /* ArrayAccess */

    public function offsetExists($offset): bool
    {
        $special = $this->getSpecialThemepacks();

        foreach ($special as $specialTheme) {
            if ($specialTheme->getId() === $offset) {
                return true;
            }
        }

        return isset($this->loadedThemepacks[$offset]);
    }

    public function offsetGet($offset): mixed
    {
        $special = $this->getSpecialThemepacks();

        foreach ($special as $specialTheme) {
            if ($specialTheme->getId() == $offset) {
                return $specialTheme;
            }
        }

        return $this->loadedThemepacks[$offset] ?? null;
    }

    public function offsetSet($offset, $value): void
    {
        throw new ISE("Theme substitution in runtime is prohbited");
    }

    public function offsetUnset($offset): void
    {
        $this->uninstall($offset);
    }

    /* /ArrayAccess */

    public function uninstall(string $id): bool
    {
        return false;

        if (!isset($loadedThemepacks[$id])) {
            return false;
        }

        rmdir(OPENVK_ROOT . "/themepacks/$id");
        unset($loadedThemepacks[$id]);
        if (function_exists("apcu_enabled") && apcu_enabled()) {
            apcu_delete(self::APCU_CACHE_KEY);
        }
        return true;
    }
}

/* Special themepacks */

class DefaultThemepack
{
    public function hasStyles(): bool
    {
        return true;
    }
    public function isEnabled(): bool
    {
        return true;
    }
    public function overridesTemplates(): bool
    {
        return false;
    }
    public function inheritDefault(): bool
    {
        return true;
    }
    public function getId(): string
    {
        return "ovk";
    }
    public function getVersion(): string
    {
        return "actual";
    }
    public function getFaviconURL(): string
    {
        return "/assets/packages/static/openvk/img/favicon/main.ico";
    }
    public function hasStylesheet(): bool
    {
        return false;
    }
    public function getStyles(): array
    {
        return [
            "css/revisions/modern_controls.css",
        ];
    }
    public function getName(): string
    {
        return "OpenVK (" . tr("default") . ")";
    }
}

class OpenVKIn2019_2026Themepack
{
    public function hasStyles(): bool
    {
        return true;
    }
    public function isEnabled(): bool
    {
        return true;
    }
    public function overridesTemplates(): bool
    {
        return false;
    }
    public function inheritDefault(): bool
    {
        return true;
    }
    public function getId(): string
    {
        return "ovk1";
    }
    public function getVersion(): string
    {
        return "actual";
    }
    public function getFaviconURL(): string
    {
        return "/assets/packages/static/openvk/img/favicon/main.ico";
    }
    public function hasStylesheet(): bool
    {
        return false;
    }
    public function getName(): string
    {
        return tr("openvk_themepack1", "OpenVK");
    }
    public function getStyles(): array
    {
        return [];
    }
}

class MobileThemepack
{
    public function hasStyles(): bool
    {
        return true;
    }
    public function isEnabled(): bool
    {
        return false;
    }
    public function overridesTemplates(): bool
    {
        return false;
    }
    public function inheritDefault(): bool
    {
        return true;
    }
    public function getId(): string
    {
        return "mobile_ovk";
    }
    public function getVersion(): string
    {
        return "actual";
    }
    public function getFaviconURL(): string
    {
        return "/assets/packages/static/openvk/img/favicon/main.ico";
    }
    public function hasStylesheet(): bool
    {
        return false;
    }
    public function getName(): string
    {
        return "OpenVK Mobile";
    }
}
