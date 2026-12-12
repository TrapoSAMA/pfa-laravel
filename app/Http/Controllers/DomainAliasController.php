<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AccountFormValues;
use App\Support\DomainAliases;
use App\Support\HandlerNavigation;
use App\Support\Pfa\Config;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final readonly class DomainAliasController
{
    private const PREFILL = ['alias_domain', 'target_domain'];

    public function __construct(private DomainAliases $aliases) {}

    /** @param array<string, string> $labels */
    public function form(Request $request, string $id, string $username, string $language, array $labels, bool $canCreateDomain): RedirectResponse|View
    {
        $new = $id === '';
        /** @var list<string> $domains */
        $domains = list_domains_for_admin($username);
        $back = HandlerNavigation::back($request, 'list-virtual.php', 'aliasdomain');
        $values = $new ? [] : $this->aliases->find($domains, $id);
        if ($values === null) {
            return $back->with('pfa.admin_errors', ['alias_domain' => Config::lang('alias_domain_does_not_exist')]);
        }

        $fields = $this->aliases->fields($domains, $new, allowNewSource: $new && $canCreateDomain);
        $allowNewSource = $new && $canCreateDomain && ($fields['alias_domain']['type'] ?? null) === 'enum';
        if ($new && ($allowNewSource ? empty($fields['target_domain']['options']) : empty($fields['alias_domain']['options']))) {
            return $back->with('pfa.admin_errors', [Config::lang('pCreate_alias_domain_error4')]);
        }
        $canEdit = $new || ! empty($values['_can_edit']);

        if ($new) {
            foreach (self::PREFILL as $field) {
                $value = $request->query($field) ?? $request->session()->get("pfa.prefill.aliasdomain.$field");
                if (isset($fields[$field]) && is_string($value) && $value !== '') {
                    $fields[$field]['default'] = $value;
                }
            }
        }

        $errors = [];
        $sourceInput = $request->isMethod('POST') ? $request->request : $request->query;
        $createSource = $allowNewSource && $sourceInput->getBoolean('create_domain_alias_source');
        $newSource = $createSource ? ($sourceInput->get('new_domain_alias_source') ?? '') : '';
        abort_unless(is_string($newSource), 400);
        $action = $new ? ['table' => 'aliasdomain'] : ['table' => 'aliasdomain', 'edit' => $id];
        if ($request->isMethod('POST')) {
            abort_if(! $canEdit || $request->input('reset_totp') === '1', 403);
            try {
                // Domain alias fields persist scalar values, including custom fields.
                $changes = AccountFormValues::from($request->input('value'), $fields, expandLists: false);
            } catch (InvalidArgumentException) {
                abort(400);
            }

            $defaults = array_intersect_key(array_map(static fn (array $field) => $field['default'], $fields), array_flip(self::PREFILL));
            [$messages, $errors] = $createSource
                ? $this->aliases->createWithNewSource($username, $domains, strtolower(trim($newSource)), $changes, $defaults)
                : $this->aliases->save($domains, $new ? null : $id, $changes, $defaults);
            if ($errors === [] || $messages !== []) {
                $prefill = $createSource ? ['target_domain' => $changes['target_domain'] ?? null] : ($new ? $changes : ['alias_domain' => $id] + $changes);
                foreach (self::PREFILL as $field) {
                    if (isset($prefill[$field])) {
                        $request->session()->put("pfa.prefill.aliasdomain.$field", $prefill[$field]);
                    }
                }

                return $this->result($back, $messages, $errors);
            }
            $values = $changes + $values;
        }

        return view('postfixadmin.edit-item', [
            'allowNewDomainAliasSource' => $allowNewSource,
            'actionUrl' => route('postfixadmin.admin.edit', $action),
            'backUrl' => $back->getTargetUrl(),
            'canEdit' => $canEdit,
            'canReset' => false,
            'createDomainAliasSource' => $createSource,
            'newDomainAliasSource' => $newSource,
            'errors' => $errors,
            'fields' => $fields,
            'heading' => $labels['pCreate_alias_domain_welcome'],
            'labels' => $labels,
            'language' => $language,
            'submit' => $labels[$new ? 'add_alias_domain' : 'save'],
            'table' => 'aliasdomain',
            'values' => $values,
        ]);
    }

    public function toggle(Request $request, string $id, string $username, string|int $active): RedirectResponse
    {
        /** @var list<string> $domains */
        $domains = list_domains_for_admin($username);
        try {
            [$messages, $errors] = $this->aliases->setActive($domains, $id, $active);
        } catch (InvalidArgumentException) {
            abort(400);
        } catch (DomainException) {
            abort(403);
        }

        return $this->result(HandlerNavigation::back($request, 'list-virtual.php', 'aliasdomain'), $messages, $errors);
    }

    public function delete(Request $request, string $id, string $username): RedirectResponse
    {
        /** @var list<string> $domains */
        $domains = list_domains_for_admin($username);
        $record = $this->aliases->find($domains, $id);
        abort_if($record !== null && empty($record['_can_delete']), 403);
        [$messages, $errors] = $this->aliases->delete($domains, $id);

        return $this->result(HandlerNavigation::back($request, 'list-virtual.php', 'aliasdomain'), $messages, $errors);
    }

    /**
     * @param  array<array-key, string>  $messages
     * @param  array<array-key, string>  $errors
     */
    private function result(RedirectResponse $back, array $messages, array $errors): RedirectResponse
    {
        return $back->with(['pfa.admin_errors' => $errors, 'pfa.admin_messages' => $messages]);
    }
}
