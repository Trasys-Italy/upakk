<?php
declare(strict_types=1);
// Central policy: permissions are explicit, never inferred from rank or menu visibility.
function roleCatalog():array{return [
 'technical_admin'=>['Amministratore Tecnico',['dashboard.view','profile.self','users.directory','users.technical.manage','users.operational.provision','smtp.manage','backup.manage','plugins.manage','staging.manage','content.promote','updates.manage','security.manage','settings.technical','newsletter.manage']],
 'operational_admin'=>['Amministratore Operativo',['dashboard.view','profile.self','users.directory','users.operational.manage','posts.manage','posts.publish','pages.manage','media.manage','seo.manage','analytics.view','ai.manage','commerce.manage','logistics.manage','catalog.manage','catalog.publish','stock.manage','retail.manage','crm.manage','crm.view','crm.export','social.connect','social.compose','social.publish','ads.draft','ads.spend.approve','inbox.reply','settings.operational','content.promote','newsletter.manage']],
 'editorial_manager'=>['Responsabile editoriale',['dashboard.view','profile.self','posts.review','media.manage']],
 'editor'=>['Editor',['dashboard.view','profile.self','posts.draft','media.upload','social.compose']],
 'author'=>['Autore',['dashboard.view','profile.self','posts.own.draft']],
 'seo_manager'=>['Responsabile SEO',['dashboard.view','profile.self','seo.manage','analytics.view']],
 'marketing'=>['Marketing',['dashboard.view','profile.self','marketing.manage','analytics.view','newsletter.manage','social.compose','social.publish','ads.draft','ads.spend.approve','inbox.reply','crm.view','crm.manage']],
 'commercial_director'=>['Direttore Commerciale / Supervisor',['dashboard.view','profile.self','sales.supervise','discount.approve','below_cost.approve','inventory.adjust']],
 'area_manager'=>['Area Manager',['dashboard.view','profile.self','sales.area','discount.approve','inventory.adjust']],
 'store_manager'=>['Store Manager',['dashboard.view','profile.self','sales.store','discount.within_limit']],
 'ecommerce_manager'=>['E-commerce Manager',['dashboard.view','profile.self','commerce.manage','catalog.manage','catalog.publish','stock.manage']],
 'department_manager'=>['Responsabile Reparto',['dashboard.view','profile.self','sales.department','discount.within_limit']],
 'salesperson'=>['Commerciale',['dashboard.view','profile.self','sales.sell','crm.leads','inbox.reply','discount.within_limit']],
 'sales_agent'=>['Agente',['dashboard.view','profile.self','crm.leads']], // 10/12/2026: agenti di vendita censiti nel Core, lavorano i lead assegnati nel CRM
 'cashier'=>['Cassiere / Addetto vendita',['dashboard.view','profile.self','pos.sell','discount.within_limit']],
 'buyer'=>['Buyer',['dashboard.view','profile.self','purchase.within_budget','catalog.manage','stock.manage']],
 'logistics_manager'=>['Responsabile Logistica',['dashboard.view','profile.self','logistics.manage','stock.manage']],
 'warehouse_worker'=>['Magazziniere',['dashboard.view','profile.self','inventory.move','stock.manage']],
 'accounting'=>['Contabilità',['dashboard.view','profile.self','accounting.manage']],
 'customer_support'=>['Assistenza clienti',['dashboard.view','profile.self','support.manage']]
];}
function roleAllows(string $role,string $permission):bool{return in_array($permission,roleCatalog()[$role][1]??[],true);}
function backendSectionPermission(string $section):?string{return [
 'home'=>'dashboard.view','profile'=>'profile.self','users'=>'users.directory','smtp'=>'smtp.manage','backup'=>'backup.manage','plugins'=>'plugins.manage','staging'=>'staging.manage','updates'=>'updates.manage','security'=>'security.manage','settings'=>'settings.technical',
 'posts'=>'posts.manage','review'=>'posts.review','pages'=>'pages.manage','media'=>'media.manage','seo'=>'seo.manage','analytics'=>'analytics.view','newsletter'=>'newsletter.manage','social'=>'social.compose','crm'=>'crm.view','ai'=>'ai.manage','commerce'=>'commerce.manage','logistics'=>'logistics.manage','products'=>'catalog.manage','stock'=>'stock.manage','promote'=>'content.promote'
 ][$section]??null;}
/** Sezione del pannello tecnico consentita: sezioni del Core per permesso; sezioni dei plugin attivi (p-<plugin>-<id>) con il permesso del plugin. */
function backendSectionAllowed(string $role,mixed $section,?object $runtime):bool{
 if(!is_string($section))return false;
 $perm=backendSectionPermission($section);
 if($perm!==null)return roleAllows($role,$perm);
 if(!str_starts_with($section,'p-')||$runtime===null||!isset($runtime->sections[$section])||!function_exists('twcPluginAllowed'))return false;
 return twcPluginAllowed($role,(string)$runtime->sections[$section]['permission']);
}
/** Sezioni del pannello operativo: la redazione si apre con qualsiasi permesso editoriale (editor del Core, regole TPS v1.2). */
function operationalSectionAllowed(string $role,string $section):bool{
 $any=['review'=>['posts.review','posts.publish','posts.manage','posts.draft'],'posts'=>['posts.manage','posts.publish','posts.review','posts.draft','posts.own.draft'],'media'=>['media.manage','media.upload'],'social'=>['social.compose','social.publish','ads.draft','ads.spend.approve','social.connect','inbox.reply'],'crm'=>['crm.view','crm.manage','crm.leads']][$section]??[backendSectionPermission($section)??''];
 foreach($any as $p)if($p!==''&&roleAllows($role,$p))return true;
 return false;
}
function backendActionPermission(string $action):?string{return [
 'release_token_save'=>'updates.manage','release_token_remove'=>'updates.manage','release_start'=>'updates.manage','release_refresh'=>'updates.manage','release_pair'=>'updates.manage','promote_push'=>'content.promote','promote_link_save'=>'staging.manage','promote_link_test'=>'staging.manage','promote_link_remove'=>'staging.manage','backup_keys'=>'backup.manage','backup_drive_save'=>'backup.manage','backup_drive_connect'=>'backup.manage','backup_now'=>'backup.manage','plugin_activate'=>'plugins.manage','plugin_deactivate'=>'plugins.manage','plugin_update'=>'plugins.manage','plugin_release'=>'plugins.manage','plugin_unlock'=>'plugins.manage','plugin_toggle'=>'plugins.manage','tps_security_keys'=>'security.manage','tps_security_activate'=>'security.manage','tps_security_disable'=>'security.manage', 'plugin_prepare'=>'plugins.manage','plugin_install'=>'plugins.manage','plugin_remove'=>'plugins.manage','logout'=>'profile.self','invite_save'=>'users.operational.provision','invite_send'=>'users.operational.provision','invite_save_send'=>'users.operational.provision','invite_revoke'=>'users.operational.provision','operational_provision'=>'users.operational.provision','admin_profile_save'=>'users.technical.manage','change_password'=>'profile.self','change_email'=>'profile.self','mfa_begin'=>'profile.self','mfa_finish'=>'profile.self','mfa_cancel'=>'profile.self','smtp_save'=>'smtp.manage','smtp_test'=>'smtp.manage','revoke_others'=>'security.manage'
 ][$action]??null;}
// Transitional identity adapter: only the existing verified singleton may enter the legacy dashboard.
// Do not derive role from request/session input. Future identities need their own authenticated adapter.
function legacyBackendRole(array $admin):string{return ((string)($admin['id']??'')==='1')?'technical_admin':'';}

 // Administrative identities are not interchangeable with ordinary roles.
function assignableRoles(string $actor,string $targetRole):array{
 if($actor!=='operational_admin'||!roleAllows($actor,'users.operational.manage')||!isset(roleCatalog()[$targetRole])||in_array($targetRole,['technical_admin','operational_admin'],true))return [];
 return array_filter(roleCatalog(),fn($id)=>!in_array($id,['technical_admin','operational_admin'],true),ARRAY_FILTER_USE_KEY);
}
function canChangeUserRole(string $actor,string $targetRole,string $newRole,bool $self):bool{
 return !$self&&isset(assignableRoles($actor,$targetRole)[$newRole]);
}

/** Area protetta /preview (bozze da approvare): editor e amministratori. */
function reviewRoleAllowed(string $role):bool{return in_array($role,['editor','editorial_manager','operational_admin','technical_admin'],true);}
