<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\DomainAliases;
use App\Support\HandlerNavigation;
use App\Support\Pfa\Config;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final readonly class DomainAliasController
{
    private const PREFILL = ['alias_domain', 'target_domain'];

    public function __construct(private DomainAliases $aliases) {}

    /** @param array<string, string> $labels */
    public function form(Request $request, string $id, string $username, string $language, array $labels): RedirectResponse|View
    {
        $new = $id === '';
        /** @var list<string> $domains */
        $domains = list_domains_for_admin($username);
        $back = HandlerNavigation::back($request, 'list-virtual.php', 'aliasdomain');
        $values = $new ? [] : $this->aliases->find($domains, $id);
        if ($values === null) {
            return $back->with('pfa.admin_errors', ['alias_domain' => Config::lang('alias_domain_does_not_exist')]);
        }

        $fields = $this->aliases->fields($domains, $new);
        if ($new && empty($fields['alias_domain']['options'])) {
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
        $action = $new ? ['table' => 'aliasdomain'] : ['table' => 'aliasdomain', 'edit' => $id];
        if ($request->isMethod('POST')) {
            abort_if(! $canEdit || $request->input('reset_totp') === '1', 403);
            $input = $request->input('value');
            if (! is_array($input)) {
                abort(400);
            }
            $changes = [];
            foreach ($fields as $field => $definition) {
                if ($definition['editable'] && $definition['display_in_form'] && array_key_exists($field, $input)) {
                    $value = $input[$field] ?? '';
                    if (! is_scalar($value)) {
                        abort(400);
                    }
                    $changes[$field] = (string) $value;
                }
            }

            $defaults = array_intersect_key(array_map(static fn (array $field) => $field['default'], $fields), array_flip(self::PREFILL));
            [$messages, $errors] = $this->aliases->save($domains, $new ? null : $id, $changes, $defaults);
            if ($errors === []) {
                $prefill = $new ? $changes : ['alias_domain' => $id] + $changes;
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
            'actionUrl' => route('postfixadmin.admin.edit', $action),
            'backUrl' => $back->getTargetUrl(),
            'canEdit' => $canEdit,
            'canReset' => false,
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

    public function toggle(Request $request, string $id, string $username, string $active): RedirectResponse
    {
        /** @var list<string> $domains */
        $domains = list_domains_for_admin($username);
        $record = $this->aliases->find($domains, $id);
        abort_if($record !== null && empty($record['_can_edit']), 403);
        abort_unless(isset($this->aliases->fields($domains)['active']), 400);
        [$messages, $errors] = $this->aliases->save($domains, $id, ['active' => $active]);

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
