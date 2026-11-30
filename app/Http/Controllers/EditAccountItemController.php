<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AccountFormValues;
use App\Support\AdminPassword;
use App\Support\HandlerNavigation;
use App\Support\MailboxName;
use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Illuminate\Contracts\View\View;
use App\Support\Pfa\AccountRecord;
use App\Support\Pfa\Admin;
use App\Support\Pfa\AccountWrite;
use App\Support\Pfa\AccountRead;
use App\Support\Pfa\Alias;
use App\Support\Pfa\Languages;
use App\Support\Pfa\Mailbox;

final class EditAccountItemController
{
    public function __invoke(Request $request, PostfixAdmin $backend, DomainAliasController $domainAlias, MailboxName $mailboxName, AdminPassword $adminPassword): RedirectResponse|View
    {
        $session = $request->session();
        $portal = $request->is('users/*') ? 'mailbox' : 'admin';
        if ($session->has("pfa.{$portal}_pending")) {
            return redirect()->route("postfixadmin.$portal.mfa");
        }
        $username = $session->get("pfa.$portal.username");
        if (! is_string($username)) {
            return redirect()->route("postfixadmin.$portal.login");
        }
        $isAdmin = $portal === 'admin';

        $table = $request->input('table');
        $id = $request->input('edit', '');
        abort_unless(is_string($table) && PostfixAdmin::supportsWebTable($table) && is_string($id), 400);
        abort_if(! $isAdmin && ! in_array($table, ['alias', 'mailboxname', 'totpexception'], true), 403);
        abort_unless($backend->hasSupportedSchema(), 503);

        if ($isAdmin) {
            $account = $backend->activeAdmin($username);
            $roles = ! empty($account['superadmin']) ? ['admin', 'global-admin'] : ['admin'];
        } else {
            $mailbox = table_by_key('mailbox');
            $account = db_query_one("SELECT username FROM $mailbox WHERE username = :username AND active = :active", ['username' => $username, 'active' => true]);
            $roles = ['user'];
            if ($table === 'alias') {
                abort_unless(Config::bool('edit_alias'), 403);
            }
        }
        abort_if($account === null, 403);

        $language = $session->get('pfa.language', Languages::check_language(false));
        $labels = $backend->labels($language);
        $username = $account['username'];

        if ($table === 'mailboxname') {
            abort_if($isAdmin || $id === '', 403);

            return $this->mailboxNameForm($request, $mailboxName, $username, $id, $language, $labels);
        }

        if ($table === 'adminpassword') {
            return $this->adminPasswordForm($request, $adminPassword, $username, $language, $labels);
        }

        if ($table === 'aliasdomain') {
            return $backend->asActor($username, $roles, fn () => $domainAlias->form($request, $id, $username, $language, $labels));
        }

        return $backend->asActor($username, $roles, fn () => $this->handleForm($request, $table, $id, $username, $isAdmin, $language, $labels));
    }

    /** @param array<string, string> $labels */
    private function mailboxNameForm(Request $request, MailboxName $mailboxName, string $username, string $id, string $language, array $labels): RedirectResponse|View
    {
        $back = redirect()->route('postfixadmin.mailbox.main');
        $values = $mailboxName->find($username, $id);
        if ($values === null) {
            return $back->with('pfa.admin_errors', [Config::lang_f('edit_not_allowed', $id)]);
        }

        $fields = $mailboxName->fields();
        $canEdit = ! empty($values['_can_edit']);
        $errors = [];
        if ($request->isMethod('POST')) {
            abort_if(! $canEdit || $request->input('reset_totp') === '1', 403);
            try {
                $changes = AccountFormValues::from($request->input('value'), $fields, expandLists: false);
            } catch (InvalidArgumentException) {
                abort(400);
            }

            [$messages, $errors] = $mailboxName->update($username, $id, $changes['name'] ?? null);
            if ($messages !== []) {
                return $back->with(['pfa.admin_errors' => $errors, 'pfa.admin_messages' => $messages]);
            }
            $values = $changes + $values;
        }

        return view('postfixadmin.edit-item', [
            'actionUrl' => route('postfixadmin.mailbox.edit', ['table' => 'mailboxname', 'edit' => $id]),
            'backUrl' => $back->getTargetUrl(),
            'canEdit' => $canEdit,
            'canReset' => false,
            'errors' => $errors,
            'fields' => $fields,
            'heading' => $labels['pUsersMenu_edit_name'],
            'labels' => $labels,
            'language' => $language,
            'submit' => $labels['save'],
            'table' => 'mailboxname',
            'values' => $values,
        ]);
    }

    /** @param array<string, string> $labels */
    private function adminPasswordForm(Request $request, AdminPassword $password, string $username, string $language, array $labels): RedirectResponse|View
    {
        $back = redirect()->route('postfixadmin.admin.main');
        $values = $password->find($username);
        if ($values === null) {
            return $back->with('pfa.admin_errors', ['username' => $labels['admin_does_not_exist']]);
        }

        $canEdit = ! empty($values['_can_edit']);
        $fields = $password->fields();
        $errors = [];
        if ($request->isMethod('POST')) {
            abort_if(! $canEdit || $request->input('reset_totp') === '1', 403);
            try {
                $input = AccountFormValues::from($request->input('value'), $fields, expandLists: false);
            } catch (InvalidArgumentException) {
                abort(400);
            }

            $errors = $password->change($username, $input['oldpass'] ?? '', $input['password'] ?? '', $input['password2'] ?? '');
            if ($errors === []) {
                return $back->with('pfa.admin_messages', ['success' => Config::lang_f('pPassword_result_success', $username)]);
            }
        }

        return view('postfixadmin.edit-item', [
            'actionUrl' => route('postfixadmin.admin.edit', ['table' => 'adminpassword', 'edit' => $username]),
            'backUrl' => $back->getTargetUrl(),
            'canEdit' => $canEdit,
            'canReset' => false,
            'errors' => $errors,
            'fields' => $fields,
            'heading' => $labels['pPassword_welcome'],
            'labels' => $labels,
            'language' => $language,
            'submit' => $labels['change_password'],
            'table' => 'adminpassword',
            'values' => $values,
        ]);
    }

    private function handleForm(
        Request $request,
        string $table,
        string $id,
        string $username,
        bool $isAdmin,
        string $language,
        array $labels,
    ): RedirectResponse|View {
        $session = $request->session();
        $new = $id === '';
        $class = PostfixAdmin::HANDLERS[$table];
        /** @var AccountRecord $handler */
        $handler = new $class($new ? 1 : 0, $username, $isAdmin ? 1 : 0);
        $form = $handler->webformConfig();
        $back = HandlerNavigation::back($request, $form['listview'] ?? '', $table, $isAdmin);
        abort_unless($isAdmin ? authentication_has_role($form['required_role']) : ! empty($form['user_hardcoded_field']), 403);
        abort_if(! empty($form['disable_edit_form']), 404);
        abort_if(! $isAdmin && $new && $table !== 'totpexception', 403);

        $domain = ! $new && ($handler instanceof AccountRead && ! ($handler instanceof Alias)) ? $handler->find($id) : null;
        if (! $new && ($handler instanceof AccountRead && ! ($handler instanceof Alias)) && $domain === null) {
            return $back->with('pfa.admin_errors', [$handler->getId_field() => $handler->notFoundMessage()]);
        }
        if (! (($handler instanceof AccountRead && ! ($handler instanceof Alias))) && (! $new || ! empty($form['early_init']))) {
            if (! $handler->init($id)) {
                return $back->with('pfa.admin_errors', $handler->errormsg);
            }
        }

        $formFields = $handler->getStruct();
        $idField = $handler->getId_field();
        $values = $new ? [] : ($domain ?? $handler->result());
        if ($new) {
            foreach ($form['prefill'] ?? [] as $field) {
                $value = $request->query($field, $session->get("pfa.prefill.$table.$field"));
                if (is_string($value) && $value !== '') {
                    $handler->prefill($field, $value);
                }
            }
            $formFields = $handler->getStruct();
        }

        $canEdit = $new || ! empty($values['_can_edit']);
        $canReset = $canEdit && ! $new && $isAdmin && in_array($table, ['mailbox', 'admin'], true) && Config::bool('totp');
        $actionName = $isAdmin ? 'postfixadmin.admin.edit' : 'postfixadmin.mailbox.edit';
        $actionUrl = route($actionName, $id === '' ? ['table' => $table] : ['table' => $table, 'edit' => $id]);
        if ($request->isMethod('POST')) {
            abort_unless($canEdit, 403);

            if ($request->input('reset_totp') === '1') {
                abort_unless($canReset, 403);
                abort_unless($handler instanceof Admin ? $handler->resetMfa($id) : ($handler instanceof Mailbox && $handler->resetMfa()), 403);

                return redirect($actionUrl)->with('pfa.admin_messages', [Config::lang_f('pTOTP_reset_success', $id)]);
            }

            try {
                $values = AccountFormValues::from($request->input('value'), $formFields);
            } catch (InvalidArgumentException) {
                abort(400);
            }
            if (! $new) {
                $values[$idField] = $id;
            } elseif (empty($formFields[$idField]['display_in_form'])) {
                $values[$idField] = ! empty($formFields[$idField]['editable']) ? $handler->mergeId($values) : '';
            }
            if (! isset($values[$idField]) || ! is_string($values[$idField])) {
                $values[$idField] = '';
            }

            if ($handler instanceof AccountWrite) {
                $result = $new ? $handler->create($values[$idField], $values) : $handler->update($values[$idField], $values);
                if ($result['saved']) {
                    foreach ($form['prefill'] ?? [] as $field) {
                        if (isset($values[$field])) {
                            $session->put("pfa.prefill.$table.$field", $values[$field]);
                        }
                    }

                    return $back->with(['pfa.admin_errors' => $result['errors'], 'pfa.admin_messages' => $result['messages']]);
                }
                $handler->errormsg = $result['errors'];
            } elseif ($handler->init($values[$idField]) && $handler->set($values) && $handler->save()) {
                foreach ($form['prefill'] ?? [] as $field) {
                    if (isset($values[$field])) {
                        $session->put("pfa.prefill.$table.$field", $values[$field]);
                    }
                }

                return $back->with(['pfa.admin_errors' => $handler->errormsg, 'pfa.admin_messages' => $handler->infomsg]);
            }
            $formFields = $handler->getStruct();
        }

        return view('postfixadmin.edit-item', [
            'actionUrl' => $actionUrl,
            'backUrl' => $back->getTargetUrl(),
            'canEdit' => $canEdit,
            'canReset' => $canReset,
            'errors' => $handler->errormsg,
            'fields' => $formFields,
            'heading' => $labels[$form[$new ? 'formtitle_create' : 'formtitle_edit']],
            'labels' => $labels,
            'language' => $language,
            'submit' => $labels[$new ? $form['create_button'] : 'save'],
            'table' => $table,
            'values' => $values,
        ]);
    }
}
