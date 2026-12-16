<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Audit;
use App\Support\Settings;
use App\Support\SettingsCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Business policies an admin may tune (permission settings.manage). Every change is audited with before/after. */
class SettingsAdminController extends Controller
{
    /** GET /admin/settings */
    public function index(): JsonResponse
    {
        return response()->json(['data' => ['groups' => SettingsCatalog::groups(), 'items' => $this->items()]]);
    }

    /**
     * PATCH /admin/settings  {values: {key: value, ...}, reason?: string}
     * All-or-nothing: one invalid value changes nothing. Unchanged values are ignored.
     */
    public function update(Request $r): JsonResponse
    {
        $r->validate(['values' => ['required', 'array', 'min:1'], 'reason' => ['nullable', 'string', 'max:500']]);
        $values = (array) $r->input('values');

        $errors = [];
        foreach ($values as $key => $raw) {
            if (! is_string($key) || ! SettingsCatalog::isEditable($key)) {
                throw ValidationException::withMessages(['values' => ['This setting cannot be changed here.']]);
            }
            $v = Validator::make(['v' => $raw], SettingsCatalog::rulesFor($key), [], ['v' => strtolower(SettingsCatalog::describe($key)['label'])]);
            foreach ($v->errors()->messages() as $path => $messages) {
                // v.2 -> values.<key>.2, so the screen can show it next to the right field.
                $errors['values.'.$key.substr($path, 1)] = $messages;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $changed = DB::transaction(function () use ($values, $r) {
            $changed = [];
            foreach ($values as $key => $raw) {
                $new = SettingsCatalog::normalise($key, $raw);
                $old = Settings::get($key);
                if ($new === $old) {
                    continue;
                }
                // Lock the row (if any) so two admins saving at once record a true before value.
                Setting::where('key', $key)->lockForUpdate()->first();
                Settings::set($key, $new, $r->user()->id);
                Audit::record('setting.updated', null, ['key' => $key, 'value' => $old], ['key' => $key, 'value' => $new], $r->input('reason'));
                $changed[] = $key;
            }

            return $changed;
        });

        return response()->json(['data' => ['groups' => SettingsCatalog::groups(), 'items' => $this->items()], 'meta' => ['changed' => $changed]]);
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        $defaults = config('uhc.settings');
        $overrides = Setting::query()->pluck('updated_at', 'key');
        $out = [];
        foreach (Settings::all() as $key => $value) {
            $d = SettingsCatalog::describe($key);
            $out[] = [
                'key' => $key,
                'group' => $d['group'],
                'label' => $d['label'],
                'help' => $d['help'] ?? null,
                'type' => $d['type'],
                'min' => $d['min'] ?? null,
                'max' => $d['max'] ?? null,
                'editable' => SettingsCatalog::isEditable($key),
                'value' => $value,
                'default' => $defaults[$key],
                'changed_at' => isset($overrides[$key]) ? $overrides[$key]->toIso8601String() : null,
            ];
        }

        return $out;
    }
}
