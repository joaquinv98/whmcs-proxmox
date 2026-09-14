-- Run once against WHMCS before activating this module version. Runtime performs no DDL.
CREATE TABLE IF NOT EXISTS mod_proxmox_provisioning (
    service_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    server_id BIGINT UNSIGNED NOT NULL,
    vmid BIGINT UNSIGNED NOT NULL,
    template_id BIGINT UNSIGNED NOT NULL,
    marker VARCHAR(100) NOT NULL,
    previous_description MEDIUMTEXT NULL,
    stage VARCHAR(30) NOT NULL,
    network TEXT NULL
) ENGINE=InnoDB;

-- Service routing/cooldown fields must not be writable through client product forms.
-- Verify the field inventory before applying; never import client-supplied VM IDs as trusted routing.
UPDATE tblcustomfields SET adminonly = '1', showorder = '0'
WHERE type = 'product' AND fieldname IN ('VMID', 'IP', 'Last Reinstall Time')
AND (relid = 0 OR relid IN (SELECT id FROM tblproducts WHERE servertype = 'proxmox_custom'));
