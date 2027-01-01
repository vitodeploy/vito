if ! sudo -u postgres psql -c "SELECT r.rolname                  AS username,
       ''                         as host,
       COALESCE(STRING_AGG(d.datname, '|'), '') AS databases
FROM pg_roles r
         LEFT JOIN
     pg_database d ON (d.datdba = r.oid OR EXISTS (SELECT 1 FROM aclexplode(d.datacl) a WHERE a.grantee = r.oid)) AND has_database_privilege(r.oid, d.oid, 'CONNECT') AND d.datname !~ '[[:cntrl:]|]'
WHERE r.rolcanlogin AND r.rolname !~ '[[:cntrl:]|]'
GROUP BY r.rolname
ORDER BY r.rolname;";
then
    echo 'VITO_SSH_ERROR' && exit 1
fi
