-- creacion del usuario super admin
INSERT INTO cmms_test.users
    (empresa_id, username, name, ap_paterno, email, password, role_id, active, ui_design, client_id, created_at, updated_at)
VALUES
    (0, 'super.test', 'Super', 'super', 'super@super.test',
     '$2y$12$aTW9X5CD.WpCVbDgI6dTCu99xAKdf4CxpyLWDeoiYisHo2DZM4Ary',
     0, 1, 'C', 0, NOW(), NOW());


-- asignacion del rol de super admin al usuario creado
INSERT INTO cmms_test.model_has_roles (role_id, model_type, model_id)
SELECT r.id, 'US', u.id
FROM cmms_test.roles r
JOIN cmms_test.users u ON u.username = 'super.test'
WHERE r.name = 'Administrador' AND r.empresa_id = 0 AND r.guard_name = 'web';