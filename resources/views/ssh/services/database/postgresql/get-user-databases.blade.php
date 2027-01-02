@php
    $sql = "SELECT COALESCE(pg_catalog.json_agg(DISTINCT d.datname), '[]') FROM pg_catalog.pg_shdepend s"
        .' JOIN pg_catalog.pg_roles r ON r.oid = s.refobjid'
        .' JOIN pg_catalog.pg_database d ON d.oid = s.dbid OR (s.dbid = 0 AND d.datname = pg_catalog.current_database())'
        ." WHERE s.refclassid = 'pg_catalog.pg_authid'::pg_catalog.regclass AND d.datallowconn"
        .' AND r.rolname = E'.\App\Support\Sql::literal($username).";\n";
@endphp
if ! echo {{ base64_encode($sql) }} | base64 -d | sudo -u postgres psql -v ON_ERROR_STOP=1 -tA; then
    echo 'VITO_SSH_ERROR' && exit 1
fi
