<?php

declare(strict_types=1);

namespace App\Support\Pfa;

use App\Support\PostfixAdminDatabase;
use Illuminate\Database\Query\Builder;

final readonly class DomainScope
{
    public function __construct(
        private string $username,
        private PostfixAdminDatabase $database = new PostfixAdminDatabase,
    ) {}

    private function activeActor(): Builder
    {
        return $this->database->table('admin')->where('username', $this->username)->where('active', true);
    }

    public function active(): bool
    {
        return $this->username !== '' && $this->activeActor()->exists();
    }

    public function global(): bool
    {
        return $this->username !== '' && $this->activeActor()->where('superadmin', true)->exists();
    }

    public function domains(): Builder
    {
        $query = $this->database->table('domain')->where('domain', '<>', 'ALL');
        if ($this->global()) {
            return $query;
        }
        if (! $this->active()) {
            return $query->whereRaw('1 = 0');
        }

        $assigned = $this->database->table('domain_admins')->select('domain')
            ->where('username', $this->username)->where('active', true);

        return $query->where('active', true)->where('backupmx', false)->whereIn('domain', $assigned);
    }
}
