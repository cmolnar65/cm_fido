<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}
require_once __DIR__.'/class-cm-fido-axip-history.php';

/** One private maintenance queue per spool. Preview has no authority to apply changes. */
final class CM_FIDO_AXIP_Maintenance
{
    public const HOOK='cm_fido_axip_maintenance';
    private string $dir;

    public function __construct(private string $root)
    {
        $this->dir=$root.'/.maintenance';
        if (!is_dir($root) || is_link($root) || is_link($this->dir)
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Use the private maintenance directory for exclusive locking and atomic batch publication.
            || (!is_dir($this->dir) && !@mkdir($this->dir,0700)) || (fileperms($this->dir)&0077)) {
            throw new RuntimeException('Private maintenance directory unavailable.');
        }
    }

    private function read(string $name): array
    {
        $path=$this->dir.'/'.$name;
        if (is_link($path) || !is_file($path)) throw new RuntimeException('Missing maintenance record.');
        return json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
    }

    private function write(string $name,array $data): void
    {
        $temp=$this->dir.'/'.bin2hex(random_bytes(16)).'.tmp';
        $bytes=json_encode($data,JSON_THROW_ON_ERROR);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Use the private maintenance directory for exclusive locking and atomic batch publication.
        if (file_put_contents($temp,$bytes)!==strlen($bytes) || !rename($temp,$this->dir.'/'.$name)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Use the private maintenance directory for exclusive locking and atomic batch publication.
            @unlink($temp);
            throw new RuntimeException('Cannot persist maintenance record.');
        }
    }

    private function lock()
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use the private maintenance directory for exclusive locking and atomic batch publication.
        $lock=fopen($this->dir,'r');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Maintenance busy. Retry shortly.');
        return $lock;
    }

    public function status(): array
    {
        return is_file($this->dir.'/current') ? $this->read('current') : ['state'=>'idle'];
    }

    private function save(array $job): array
    {
        $job['updated']=time();
        if (in_array($job['state'],['complete','cancelled','expired','failed'],true)) {
            $this->write($job['id'].'.history',$job);
        }
        $this->write('current',$job);
        return $job;
    }

    public function history(): array
    {
        $history=[];
        foreach (glob($this->dir.'/*.history') ?: [] as $path) $history[]=$this->read(basename($path));
        usort($history,static fn($a,$b)=>$b['updated']<=>$a['updated']);
        return array_slice($history,0,20);
    }

    public function start(int $actor,string $operation,array $filters=[],string $mode='idle',string $rollback='',string $scheduleId=''): array
    {
        $lock=$this->lock();
        $current=$this->status();
        if (in_array($current['state'],['queued','scanning','preview','approved','waiting'],true)
            && time()<$current['expires']) throw new RuntimeException('Finish or cancel the current job.');
        if (in_array($current['state'],['queued','scanning','preview','approved','waiting'],true)) {
            $this->save(['state'=>'expired']+$current);
        }
        if (!user_can($actor,'manage_options') || !in_array($operation,['archive','restore','recover','delete'],true)
            || !in_array($mode,['idle','offline'],true)) throw new RuntimeException('Invalid request.');
        if ($rollback!=='') {
            if (!preg_match('/^[a-f0-9]{32}$/D',$rollback) || $operation!=='restore'
                || $this->read($rollback.'.history')['operation']!=='archive') throw new RuntimeException('Invalid rollback.');
            $filters=[];
        }
        $filters=array_intersect_key($filters,array_flip(['peer','kind','session','reason','status','min','max','date']));
        foreach ($filters as $key=>$value) {
            if (!is_string($value) || strlen($value)>64 || (in_array($key,['min','max'],true) && $value!=='' && !ctype_digit($value)))
                throw new RuntimeException('Invalid filter.');
            $filters[$key]=trim($value);
        }
        if ($operation==='recover') $mode='offline';
        $job = ['id'=>bin2hex(random_bytes(16)),'actor'=>$actor,'operation'=>$operation,'mode'=>$mode,
            'filters'=>$filters,'rollback'=>$rollback,'state'=>'queued','created'=>time(),'expires'=>time()+1800,
            'counts'=>[],'scanned'=>0,'total'=>0,'done'=>0,'skipped'=>0];
        if ($scheduleId !== '') {
            $job['schedule_id'] = $scheduleId;
            if ($rollback !== '' || !CM_FIDO_Queue_Schedule::spoolAuthorized($job)) throw new RuntimeException('Schedule has changed.');
        }
        return $this->save($job);
    }

    public function command(int $actor,string $id,string $command,bool $confirmDelete=false): array
    {
        $job=$this->status();
        if (!user_can($actor,'manage_options') || $id==='' || $id!==($job['id'] ?? null)) throw new RuntimeException('Stale request.');
        if ($command==='cancel') {
            $this->write($id.'.cancel',['actor'=>$actor,'time'=>time()]);
        }
        $lock=$this->lock();
        $job=$this->status();
        if ($id!==$job['id'] || !in_array($job['state'],['queued','scanning','preview','approved','waiting'],true))
            throw new RuntimeException('Job already closed.');
        if ($command==='cancel') {
            $job['state']='cancelled';
        } elseif ($command==='approve' && $job['state']==='preview' && $job['actor']===$actor
            && $job['expires']>time() && $job['total']>0 && ($job['operation'] !== 'delete' || $confirmDelete)) {
            $job['state']='approved';
            $job['expires']=time()+3600;
        } else throw new RuntimeException('Preview expired, empty or owned by another administrator.');
        return $this->save($job);
    }

    private static function matches(array $row,array $filters): bool
    {
        if (!isset($row['digest'])) return !$filters || !array_filter($filters,'strlen');
        foreach ($filters as $key=>$value) {
            if ($value==='') continue;
            $match=match ($key) {
                'min'=>$row['age']>=(int)$value*86400,
                'max'=>$row['age']<((int)$value+1)*86400,
                'date'=>gmdate('Y-m-d',$row['time'])===$value,
                default=>strcasecmp($value,(string)($row[$key] ?? ''))===0,
            };
            if (!$match) return false;
        }
        return true;
    }

    private function preview(array $job): array
    {
        $job['state']='scanning';
        $this->save($job);
        $rows=CM_FIDO_AXIP_History::scan($this->root,in_array($job['operation'], ['restore','delete'], true),function($count) use ($job) {
            if (is_file($this->dir.'/'.$job['id'].'.cancel')) throw new RuntimeException('Cancelled.');
            $this->save(['scanned'=>$count]+$job);
        });
        $rollback=$job['rollback'];
        $previous=$rollback ? $this->results($rollback) : [];
        $plan=$counts=$excluded=[];
        foreach ($rows as $id=>&$row) {
            if ($job['operation'] === 'delete' && $row['decision'] === 'restore') $row['decision'] = 'delete';
            if (!self::matches($row,$job['filters'])
                || ($rollback && (!isset($previous[$id]) || $previous[$id]!==($row['digest'] ?? null)))) {
                $excluded[$row['session']]=true;
                continue;
            }
            $key=$row['decision'].' / '.$row['reason'];
            $counts[$key]=($counts[$key] ?? 0)+1;
            if ($row['decision']!==$job['operation']) continue;
            $unit=$job['operation']==='recover' ? $row['session'] : $id;
            $plan[$unit][$id]=array_intersect_key($row,array_flip(['id','peer','digest','session','time']));
        }
        unset($row);
        if ($job['operation']==='recover') $plan=array_diff_key($plan,$excluded);
        $this->write($job['id'].'.report',$rows);
        $this->write($job['id'].'.plan',array_values($plan));
        $job['manifest']=hash_file('sha256',$this->dir.'/'.$job['id'].'.plan');
        $job['scanned']=count($rows);
        $job['counts']=$counts;
        $job['total']=count($plan);
        $job['state']='preview';
        $job['expires']=time()+1800;
        if (isset($job['schedule_id'])) {
            if (!CM_FIDO_Queue_Schedule::spoolAuthorized($job)) {
                $job['state']='cancelled';
            } else {
                $job['state']=$plan ? 'approved' : 'complete';
                $job['expires']=time()+3600;
            }
        }
        return $this->save($job);
    }

    public function report(string $id,int $page): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('Invalid report.');
        $rows=array_slice($this->read($id.'.report'),max(0,$page)*50,50);
        return array_values(array_map(static fn($r)=>array_intersect_key($r,array_flip(
            ['id','session','peer','kind','decision','reason','status','time','stored','proposals'])),$rows));
    }

    private function results(string $id): array
    {
        $path=$this->dir.'/'.$id.'.log';
        $moved=[];
        if (!is_file($path) || is_link($path)) return [];
        foreach (file($path,FILE_IGNORE_NEW_LINES) as $line) {
            $item=json_decode($line,true);
            if (($item['result'] ?? '')==='done') $moved[$item['id']]=$item['digest'];
        }
        return $moved;
    }

    /** Cron/CLI does analysis and offline work. Only the AX/IP parent runs idle slices. */
    public function tick($parentLock=null,bool $busy=false,?array &$usage=null): array
    {
        try { $lock=$this->lock(); } catch (RuntimeException $e) { return ['state'=>'busy']; }
        $job=$this->status();
        if (!in_array($job['state'],['queued','scanning','approved','waiting','preview'],true)) return $job;
        $id=$job['id'];
        $cancel=$this->dir.'/'.$id.'.cancel';
        if (is_file($cancel)) return $this->save(['state'=>'cancelled']+$job);
        if (time()>=$job['expires']) return $this->save(['state'=>'expired']+$job);
        if ($job['state']==='preview') return $job;
        $scan=in_array($job['state'],['queued','scanning'],true);
        if ($parentLock && ($scan || $job['mode']==='offline')) return $job;
        if (!$scan && $busy) {
            return $job['state']==='waiting' ? $job : $this->save(['state'=>'waiting']+$job);
        }
        try {
            clean_user_cache($job['actor']);
            if (!user_can($job['actor'],'manage_options')) return $this->save(['state'=>'cancelled']+$job);
            if (isset($job['schedule_id']) && !CM_FIDO_Queue_Schedule::spoolAuthorized($job)) {
                return $this->save(['state'=>'cancelled']+$job);
            }
            if ($scan) return $this->preview($job);
            try { $spoolLock=$parentLock ?? CM_FIDO_AXIP_Inventory::lock($this->root); }
            catch (RuntimeException $e) { return $this->save(['state'=>'waiting']+$job); }
            $deadline=microtime(true)+($parentLock ? 0.035 : 4);
            $plan=$this->read($id.'.plan');
            if (count($plan)!==$job['total'] || !hash_equals($job['manifest'],hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))))
                throw new RuntimeException('Preview changed.');
            if ($job['operation']==='restore' && $usage===null) {
                $files=glob($this->root.'/*.json');
                if ($files===false) throw new RuntimeException('Cannot check capacity.');
                $usage=['files'=>count($files),'bytes'=>array_sum(array_map('filesize',$files))];
            }
            $limit=$parentLock ? 10 : 100;
            $job['state']='approved';
            $path=$this->dir.'/'.$id.'.log';
            if (is_link($path)) throw new RuntimeException('Unsafe audit path.');
            for ($i=$job['done']+$job['skipped'];$i<$job['total'] && $limit-->0;$i++) {
                if (time()>=$job['expires']) return $this->save(['state'=>'expired']+$job);
                if (is_file($cancel)) return $this->save(['state'=>'cancelled']+$job);
                // Journal intent before changing a file. Never repeat an interrupted operation blindly.
                $interrupted=isset($job['in_flight']);
                $job['in_flight']=$i;
                $this->save($job);
                $group=$plan[$i];
                $row=reset($group);
                $restore=$job['operation']==='restore';
                $delete=$job['operation']==='delete';
                $size=@filesize($this->root.(($restore || $delete) ? '/.quarantine' : '').'/'.$row['id'].'.json');
                try {
                    if ($interrupted) {
                        if ($job['operation']==='recover') throw new RuntimeException('Recheck uncertain storage.');
                        $ok=$delete ? CM_FIDO_AXIP_Inventory::auditedDeletion($this->root,$row['id'],$row['digest'],$id)
                            : CM_FIDO_AXIP_Inventory::audited($row['id'],$row['digest'],$restore,$id);
                    } else {
                        if ($restore && (!$size || $usage['files']>=CM_FIDO_AXIP_Inventory::MAX_FILES
                            || $usage['bytes']+$size>CM_FIDO_AXIP_Inventory::MAX_BYTES)) throw new RuntimeException('Spool full.');
                        $ok=match ($job['operation']) {
                            'recover' => CM_FIDO_AXIP_History::recover($this->root,$group),
                            'delete' => CM_FIDO_AXIP_Inventory::deleteArchived($this->root,$row['id'],$row['digest'],$job['actor'],$spoolLock,$id),
                            default => CM_FIDO_AXIP_Inventory::move($this->root,$row['id'],$row['digest'],$restore,
                                $job['actor'],false,$spoolLock,true,$id),
                        };
                    }
                } catch (Throwable $error) { $ok=false; }
                if ($usage!==null && $ok && !$interrupted && !$delete) {
                    $usage['files']+=$restore ? 1 : -1;
                    $usage['bytes']+=$restore ? $size : -$size;
                }
                $result=$ok ? 'done' : 'skipped';
                $line=json_encode($row+['result'=>$result,'at'=>time()],JSON_THROW_ON_ERROR)."\n";
                if (file_put_contents($path,$line,FILE_APPEND)!==strlen($line)) throw new RuntimeException('Audit unavailable.');
                unset($job['in_flight']);
                ++$job[$result];
                $this->save($job);
                if (microtime(true)>=$deadline) break;
            }
            if ($job['done']+$job['skipped']===$job['total']) $job['state']='complete';
        } catch (Throwable $e) {
            $job['state']=is_file($cancel) ? 'cancelled' : 'failed';
        }
        return $this->save($job);
    }
}
