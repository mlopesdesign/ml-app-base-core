<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}
// The base plugin intentionally keeps app data by default.
// Remove tables/options manually only when a client project is permanently decommissioned.

// Só o cache do atualizador, que não é dado do app.
delete_site_transient( 'ml_atu_ml_app_base_core' );
delete_site_transient( 'ml_atu_ml_app_base_core_falha' );
delete_site_option( 'ml_atu_ml_app_base_core_ultima' );
