<?php
if(!defined('ABSPATH'))exit;
function aksp_menu(){add_menu_page('Akilli Story Publisher','Akilli Stories','manage_options','aksp','aksp_screen','dashicons-format-image');}
function aksp_save_settings(){
    if(!current_user_can('manage_options'))wp_die('Acesso negado.',403);check_admin_referer('aksp_settings');$old=aksp_config();$new=$old;
    foreach(['app_id','config_id','version','page_id','ig_id','hosts'] as $key){$value=$_POST[$key]??'';if(!is_string($value))aksp_notice('Configuração inválida.');$new[$key]=sanitize_text_field(wp_unslash($value));}
    foreach(['app_id','config_id','page_id','ig_id'] as $key)if(!aksp_id($new[$key]))aksp_notice('Os IDs devem conter apenas dígitos.');
    if(!aksp_valid_version($new['version']))aksp_notice('Versão inválida (ex.: v27.0).');
    foreach(preg_split('/[\s,]+/',$new['hosts'],-1,PREG_SPLIT_NO_EMPTY) as $host)if(!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||filter_var($host,FILTER_VALIDATE_IP))aksp_notice('Informe somente nomes de domínio válidos.');
    $secret=$_POST['app_secret']??'';$changed=false;
    if(!defined('AKSP_META_APP_SECRET')&&is_string($secret)&&trim($secret)!==''){try{$value=trim(wp_unslash($secret));$new['secret']=aksp_seal($value);$changed=true;}catch(Throwable $e){aksp_notice('Sodium necessário para guardar o segredo.');}}
    foreach(['app_id','config_id','version','page_id','ig_id'] as $key)if($new[$key]!==$old[$key])$changed=true;
    $new['enabled']=!$changed&&!empty($_POST['enabled'])&&!empty(aksp_connection()['token'])?1:0;
    if($changed)delete_option('aksp_connection');
    update_option('aksp_config',$new,false);aksp_notice($changed?'Configurações salvas. Autorize a Meta novamente.':'Configurações salvas.');
}
function aksp_screen(){
    if(!current_user_can('manage_options'))return;global $wpdb;$c=aksp_config();$conn=aksp_connection();$t=aksp_table();$counts=$wpdb->get_results("SELECT status,COUNT(*) n FROM $t GROUP BY status",OBJECT_K);$jobs=$wpdb->get_results("SELECT * FROM $t ORDER BY id DESC LIMIT 50");$msg=get_transient('aksp_notice_'.get_current_user_id());delete_transient('aksp_notice_'.get_current_user_id());
    ?>
    <div class="wrap"><h1 style="border-left:5px solid #f79633;padding-left:12px">Akilli Story Publisher <small>v<?php echo esc_html(AKSP_VERSION);?></small></h1>
    <?php if($msg):?><div class="notice notice-info"><p><?php echo esc_html($msg);?></p></div><?php endif;?>
    <p>Distribuição editorial em Stories. Não publica no feed nem altera o artigo.</p>
    <div style="display:flex;gap:12px;flex-wrap:wrap;margin:18px 0"><?php foreach(['published'=>'Publicados','queued'=>'Na fila','failed'=>'Falhas','uncertain'=>'Incerto'] as $k=>$label):?><div style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:16px;min-width:120px"><strong><?php echo esc_html($label);?></strong><div style="font-size:26px;margin-top:8px"><?php echo (int)($counts[$k]->n??0);?></div></div><?php endforeach;?></div>
    <h2>Configurações Meta</h2><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="aksp_settings"><?php wp_nonce_field('aksp_settings');?>
    <table class="form-table"><?php foreach(['app_id'=>'App ID','config_id'=>'OAuth Config ID','version'=>'Graph API','page_id'=>'Facebook Page ID','ig_id'=>'Instagram ID','hosts'=>'Domínios extras para imagens (separados por vírgula)'] as $k=>$label):?><tr><th><label for="aksp_<?php echo esc_attr($k);?>"><?php echo esc_html($label);?></label></th><td><input class="regular-text" type="text" id="aksp_<?php echo esc_attr($k);?>" name="<?php echo esc_attr($k);?>" value="<?php echo esc_attr($c[$k]);?>"></td></tr><?php endforeach;?>
    <tr><th><label for="aksp_secret">App Secret</label></th><td><?php if(defined('AKSP_META_APP_SECRET')):?>Definido em wp-config.php.<?php else:?><input type="password" class="regular-text" name="app_secret" id="aksp_secret" autocomplete="new-password" placeholder="<?php echo $c['secret']?'Configurado — deixe em branco':'Cole o segredo da Meta';?>"><?php endif;?></td></tr>
    <tr><th>Publicação automática</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked($c['enabled'],1);?>> Habilitar recebimento e processamento de Stories</label><p class="description">Ative somente após confirmar o tipo Business e autorizar um teste de publicação.</p></td></tr></table><?php submit_button('Salvar configurações');?></form>
    <h2>Conexão</h2><p>Callback OAuth: <code><?php echo esc_html(aksp_callback());?></code></p>
    <p><?php echo empty($conn['token'])?'Não conectado.':'Conectado localmente: '.esc_html(($conn['page_name']??'').' / @'.($conn['ig_name']??'').' — '.($conn['connected_at']??''));?> A conexão não comprova elegibilidade para Stories.</p>
    <form style="display:inline-block" method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="aksp_connect"><?php wp_nonce_field('aksp_connect');submit_button('Autorizar / reconectar Meta','primary','submit',false);?></form>
    <form style="display:inline-block;margin-left:8px" method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="aksp_disconnect"><?php wp_nonce_field('aksp_disconnect');submit_button('Desconectar localmente','secondary','submit',false);?></form>
    <h2>Integração REST</h2><p><code>POST <?php echo esc_html(rest_url('akilli-story/v1/publish'));?></code> — autenticação via Application Password de usuário autorizado a editar/publicar o artigo.</p><p>Worker: <?php echo function_exists('as_schedule_single_action')?'Action Scheduler + WP-Cron':'Fila própria + WP-Cron';?>. Próximo cron: <?php echo esc_html(wp_next_scheduled('aksp_tick')?gmdate('Y-m-d H:i:s',wp_next_scheduled('aksp_tick')).' UTC':'não agendado');?></p>
    <h2>Histórico (50 últimas tarefas)</h2><table class="widefat striped"><thead><tr><th>ID / Post</th><th>Rede</th><th>Status / etapa</th><th>Tentativas</th><th>ID publicado</th><th>Diagnóstico</th><th>Ação</th></tr></thead><tbody>
    <?php foreach($jobs as $j):?><tr><td><?php echo (int)$j->id.' / '.(int)$j->post_id;?></td><td><?php echo esc_html($j->platform);?></td><td><?php echo esc_html($j->status.' / '.$j->stage);?></td><td><?php echo (int)$j->attempts;?></td><td><?php echo esc_html($j->published_id);?></td><td><?php echo esc_html($j->error);?></td><td><?php if($j->status==='failed'&&$j->stage!=='publishing'):?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php'));?>"><input type="hidden" name="action" value="aksp_retry"><input type="hidden" name="id" value="<?php echo (int)$j->id;?>"><?php wp_nonce_field('aksp_retry');submit_button('Reprocessar','small','submit',false);?></form><?php elseif($j->status==='uncertain'):?>Verificar na rede<?php endif;?></td></tr><?php endforeach;?>
    </tbody></table></div><?php
}
