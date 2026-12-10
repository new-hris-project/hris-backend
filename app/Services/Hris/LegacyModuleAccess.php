<?php

namespace App\Services\Hris;

/**
 * The rights of a module that HRIS runs on the old API of this backend (Business Trip, Medical; the user, 09/10-12-2026).
 * The data stays in the ESS databases; HR grants menus and buttons in User Group as for every HRIS menu, and this map turns them
 * into the action keys of the old app (hris_web.<ess|om>.<feature>.<action>) that config/access_routes.php asks for.
 * A key is [menu, button]: the button null means the menu may be opened.
 */
abstract class LegacyModuleAccess
{
    /** the masters: feature => menu; view = open the menu, create/edit/delete = Add/Edit/Delete */
    public const MASTERS = [];

    /** the menus of the module (a lookup without its own key is open to each of them) */
    public const MENUS = [];

    /** full key => [menu, button] of the transactions */
    public const ACTIONS = [];

    /** the menu a refused lookup is written under in the audit */
    public const REQUEST = '';

    private const VERB = ['view' => null, 'create' => 'Add', 'edit' => 'Edit', 'delete' => 'Delete'];

    public function __construct(protected AccessService $access)
    {
    }

    /** key => [menu, button] for every key of the module */
    public static function map(): array
    {
        $out = static::ACTIONS;
        foreach (static::MASTERS as $feature => $menu) {
            foreach (self::VERB as $verb => $button) {
                $out["hris_web.ess.$feature.$verb"] = [$menu, $button];
            }
        }

        return $out;
    }

    /** whether a key of the old app belongs to the module (only these may be asked through HRIS) */
    public static function owns(string $key): bool
    {
        return array_key_exists($key, static::map());
    }

    /** @return string[] the full keys (hris_web....) the user holds */
    public function keys(object $user): array
    {
        $menus = $this->access->menus($user);
        $out = [];
        foreach (static::map() as $key => [$menu, $button]) {
            if ($menus === null || (array_key_exists($menu, $menus) && ($button === null || in_array($button, $menus[$menu], true)))) {
                $out[] = $key;
            }
        }

        return $out;
    }

    public function holds(object $user, string $key): bool
    {
        return in_array($key, $this->keys($user), true);
    }

    /** whether the user opens any menu of the module (a lookup without its own key) */
    public function opensModule(object $user): bool
    {
        $menus = $this->access->menus($user);
        if ($menus === null) {
            return true;
        }
        foreach (array_merge(static::MENUS, array_values(static::MASTERS)) as $m) {
            if (array_key_exists($m, $menus)) {
                return true;
            }
        }

        return false;
    }
}
