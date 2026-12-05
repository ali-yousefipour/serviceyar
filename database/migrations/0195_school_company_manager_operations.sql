-- Company managers have the same tenant-scoped operations as agency admins.
-- Platform administration still requires super_admin and tenant guards remain.
INSERT IGNORE INTO role_permissions(role_id,permission_id)
SELECT manager.id, rp.permission_id
FROM roles manager
JOIN roles administrator ON administrator.name='agency_admin'
JOIN role_permissions rp ON rp.role_id=administrator.id
WHERE manager.name='school_company_manager';
