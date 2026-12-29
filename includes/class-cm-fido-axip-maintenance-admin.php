<?php
declare(strict_types=1);
defined('ABSPATH') || exit;
require_once __DIR__.'/class-cm-fido-axip-maintenance.php';

final class CM_FIDO_AXIP_Maintenance_Admin
{
    public static function wake(int $delay): void
    {
        $hook=CM_FIDO_AXIP_Maintenance::HOOK;
        if (!wp_next_scheduled($hook)) wp_schedule_single_event(time()+$delay,$hook);
    }

    public static function run(): void
    {
        $queue=new CM_FIDO_AXIP_Maintenance(CM_FIDO_AXIP_Inventory::ROOT);
        // Leave a watchdog before analysis so a terminated cron request can be resumed.
        self::wake(60);
        $job=$queue->tick();
        if (!in_array($job['state'],['busy','approved','waiting','scanning','queued','preview'],true)) {
            wp_clear_scheduled_hook(CM_FIDO_AXIP_Maintenance::HOOK);
        }
    }

    public static function request(): void
    {
        if (!current_user_can('manage_options')) wp_send_json_error('Administrator access required.',403);
        check_ajax_referer(CM_FIDO_AXIP_Maintenance::HOOK);
        $data=wp_unslash($_POST);
        $action=$data['command'] ?? 'status';
        $actor=get_current_user_id();
        try {
            $queue=new CM_FIDO_AXIP_Maintenance(CM_FIDO_AXIP_Inventory::ROOT);
            $job=match ($action) {
                'start'=>$queue->start($actor,$data['operation'],$data,$data['mode'],$data['rollback'] ?? ''),
                'approve','cancel'=>$queue->command($actor,$data['id'],$action,($data['confirm_delete'] ?? '') === '1'),
                'status','report'=>$queue->status(),
                default=>throw new RuntimeException('Invalid action.')
            };
            if (in_array($action,['start','approve'],true)) self::wake(1);
            $result=['job'=>$job];
            if ($action==='report') $result['rows']=$queue->report($data['id'],(int)$data['page']);
            if ($action==='status') $result['history']=$queue->history();
            wp_send_json_success($result);
        } catch (Throwable $error) {
            wp_send_json_error('Maintenance request refused. Check permissions, job ownership, expiry and spool availability.',409);
        }
    }

    public static function controls(): void
    {
        wp_enqueue_script('cm-fido-axip-maintenance',CM_FIDO_URL.'assets/cm-fido-axip-maintenance.js',[],CM_FIDO_VERSION,true);
        ?>
        <section class="card" style="max-width:80em" id="axip-maintenance">
            <h2>Bulk spool actions</h2>
            <p>Preview all matching files across pages. Reprocess stores verified complete messages. Archive moves eligible protocol frames. Delete permanently removes eligible files from the archive.</p>
            <form>
                <?php wp_nonce_field(CM_FIDO_AXIP_Maintenance::HOOK,'_ajax_nonce',false); ?>
                <label>Action <select name="operation"><option value="archive">Archive</option><option value="recover">Reprocess verified messages</option><option value="delete">Delete from archive</option><option value="restore">Restore from archive</option></select></label>
                <button class="button" type="submit">Preview bulk action</button>
                <details><summary>Filters and worker options</summary>
                <p><label>Run <select name="mode"><option value="idle">When idle</option><option value="offline">Worker stopped</option></select></label></p>
                <p><?php foreach (['peer'=>'MAP with SSID','kind'=>'Classification','session'=>'Session ID','status'=>'Inventory status','reason'=>'Reason or duplicate status','min'=>'Min days','max'=>'Max days','date'=>'UTC date'] as $name=>$label) { ?>
                    <label style="display:inline-block"><?php echo esc_html($label); ?><br>
                    <input name="<?php echo esc_attr($name); ?>" type="<?php echo $name==='date' ? 'date' : (in_array($name,['min','max'],true) ? 'number' : 'text'); ?>" min="0" maxlength="64" size="17"></label>
                <?php } ?></p>
                </details>
            </form>
            <p role="status" aria-live="polite"></p>
            <progress value="0" max="1"></progress>
            <pre data-counts></pre>
            <button class="button button-primary" data-approve hidden>Approve preview</button>
            <button class="button" data-cancel hidden>Cancel job</button>
            <button class="button" data-report hidden>Inspect inventory</button>
            <div data-rows style="overflow:auto"></div>
            <details><summary>Recent jobs and rollback</summary><div data-history></div></details>
            <p>Reprocess waits for the AX/IP worker to be stopped. Other actions can run when it is idle. Protected records stay in place.</p>
        </section>
        <?php
        CM_FIDO_Queue_Schedule::controls('spool');
    }
}
