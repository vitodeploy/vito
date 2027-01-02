@php
    $statement = 'DROP OWNED BY '.\App\Support\Sql::identifier($username, '"').';';
    $sql = 'SELECT E'.\App\Support\Sql::literal($statement).' FROM pg_catalog.pg_roles r'
        .' WHERE r.rolname = E'.\App\Support\Sql::literal($username)
        ." AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_shdepend s WHERE s.refclassid = 'pg_catalog.pg_authid'::pg_catalog.regclass"
        ." AND s.refobjid = r.oid AND s.deptype IN ('o', 'r') AND s.classid <> 'pg_catalog.pg_default_acl'::pg_catalog.regclass)\n\\gexec\n";
@endphp
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1 -d {!! escapeshellarg(\App\Support\Sql::postgresConnection($database)) !!}; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
