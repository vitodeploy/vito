@php
    $role = \App\Support\Sql::identifier($username, '"');
    $statements = "REASSIGN OWNED BY {$role} TO ".\App\Support\Sql::identifier($owner ?? 'postgres', '"')."; DROP OWNED BY {$role};";
    $sql = 'SELECT E'.\App\Support\Sql::literal($statements).' WHERE EXISTS (SELECT 1 FROM pg_roles WHERE rolname = E'.\App\Support\Sql::literal($username).")\n\\gexec\n";
@endphp
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1 -d {!! escapeshellarg(\App\Support\Sql::postgresConnection($database)) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
