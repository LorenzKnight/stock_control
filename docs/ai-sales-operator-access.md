# AI Sales operator access

## Diagnosis (2026-12-20)

`POST public/api/discover_sales_companies.php` requires
`root_access` or `system_admin`, like the other privileged
AI Sales endpoints (approve, send, manage drafts, research,
qualify, find contacts).

`check_user_permission()` in `public/inc/functions.php`
resolves the user's role through `users.rank -> roles ->
role_permissions` and compares the minimum `permission_id`
of the role with the requested permission:

| Role | rank | Minimum permission | AI Sales |
| --- | ---: | --- | --- |
| Creator | 1 | 1 `root_access` | allowed |
| Owner | 2 | 2 `system_admin` | allowed |
| Super Admin | 3 | 3 `platform_admin` | denied |
| Administrator | 4 | 4 `ops_controller` | denied |

So a dedicated operator shown as "Administrator" in the
user list still gets `Permission denied` from prospecting.
This is a data/role assignment issue, not a reason to widen
AI Sales authorization to every Administrator: the same
gate protects approval and sending.

## Enable the dedicated operator (production, manual)

Run by Lorenz against production; Muse does not modify the
production database. First verify the current assignment:

```sql
SELECT u.user_id, u.username, u.rank, r.role_name,
       MIN(p.permission_id) AS min_permission_id
FROM users u
LEFT JOIN roles r ON r.role_id = u.rank
LEFT JOIN role_permissions rp ON rp.role_id = r.role_id
LEFT JOIN permissions p ON p.permission_id = rp.permission_id
WHERE u.user_id = 2
GROUP BY u.user_id, u.username, u.rank, r.role_name;
```

If `rank` is 4 (Administrator), promote only the dedicated
operator account to Owner (rank 2, `system_admin`, without
`root_access`):

```sql
UPDATE users
SET rank = 2
WHERE user_id = 2
  AND username = 'muse_knight'
RETURNING user_id, username, rank;
```

Re-run the verification query: `role_name` must be `Owner`
and `min_permission_id` must be 2. Then sign in again (or
refresh the session) and retry Find prospects.

Rollback, if ever needed:

```sql
UPDATE users SET rank = 4
WHERE user_id = 2 AND username = 'muse_knight'
RETURNING user_id, username, rank;
```

## PostgreSQL changes in this PR

None. No schema or seed change: granting a named production
user a role is an operational data change for Lorenz to run
and audit, not a migration shipped to every installation.
