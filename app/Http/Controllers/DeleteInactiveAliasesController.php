<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Pfa\AliasHandler;
use App\Support\PostfixAdmin;
use Config;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Support\Pfa\Languages;

final class DeleteInactiveAliasesController
{
    public function __invoke(Request $request, PostfixAdmin $backend): RedirectResponse
    {
        $session = $request->session();
        if ($session->has('pfa.admin_pending')) {
            return redirect()->route('postfixadmin.admin.mfa');
        }
        $username = $session->get('pfa.admin.username');
        if (! is_string($username)) {
            return redirect()->route('postfixadmin.admin.login');
        }

        abort_unless($backend->hasSupportedSchema(), 503);
        $admin = $backend->activeAdmin($username);
        abort_if($admin === null, 403);
        $username = $admin['username'];
        $domain = $request->input('fDomain');
        abort_unless(is_string($domain) && in_array($domain, list_domains_for_admin($username), true) && check_owner($username, $domain), 403);

        $backend->labels($session->get('pfa.language', Languages::check_language(false)));
        $roles = ! empty($admin['superadmin']) ? ['admin', 'global-admin'] : ['admin'];

        return $backend->asActor($username, $roles, function () use ($domain, $username): RedirectResponse {
            $handler = new AliasHandler(0, $username);
            $handler->getList(['domain' => $domain, 'active' => 0]);
            $deleted = 0;
            $skipped = 0;
            foreach ($handler->result() as $address => $row) {
                if (empty($row['_can_delete']) || ! $this->deleteIfInactive($username, $domain, (string) $address)) {
                    $skipped++;
                    continue;
                }
                $deleted++;
            }

            return redirect()->route('postfixadmin.admin.virtual', ['domain' => $domain, 'tab' => 'alias', 'alias_active' => 'inactive'])->with([
                'pfa.admin_messages' => [Config::lang_f('pDelete_inactive_success', (string) $deleted)],
                'pfa.admin_errors' => $skipped ? [Config::lang_f('pDelete_inactive_skipped', (string) $skipped)] : [],
            ]);
        });
    }

    private function deleteIfInactive(string $username, string $domain, string $address): bool
    {
        $db = db_connect();
        $db->beginTransaction();

        try {
            $table = table_by_key('alias');
            $lock = db_sqlite() ? '' : ' FOR UPDATE';
            $row = db_query_one("SELECT address FROM $table WHERE address = :address AND domain = :domain AND active = :active".$lock, [
                'address' => $address,
                'domain' => $domain,
                'active' => false,
            ]);
            $handler = new AliasHandler(0, $username);
            if ($row === null || ! $handler->init($address) || ! $handler->delete()) {
                $db->rollBack();

                return false;
            }
            $db->commit();

            return true;
        } catch (\Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }
}
