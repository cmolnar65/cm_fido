<?php
declare(strict_types=1);
if (!defined('ABSPATH') && PHP_SAPI!=='cli') exit;

trait CM_FIDO_Terminal_Security
{
    private array $securityForm=[];

    public function secretInput(): bool
    {
        // Only the address prompt uses normal line editing. Mask credentials and codes by default.
        if ($this->loginStage === 'security') {
            return ($this->securityForm['fields'][0] ?? null) !== 'address';
        }
        return str_starts_with($this->loginStage, 'change-');
    }

    private function beginSecurity(string $op): void
    {
        $fields=[
            'send'=>['login'],'reset'=>['login','code','new','confirm'],
            'verify'=>['current','address'],'email'=>['current','address','code'],
            'codes'=>['current'],'change'=>['current','new','confirm'],
            'activate'=>['current','new','confirm'],'share'=>['current','web','new','confirm']
        ];
        $forgot=in_array($op,['send','reset'],true);
        $a=$forgot?null:CM_FIDO_Accounts::account($this->packetId,$this->userId);
        if (!$forgot && (!$a || !$this->interactiveGuide() || ($this->pendingCaller && !in_array($op,['codes','change'],true)))) {
            $this->printLine('Account security unavailable. Ask the sysop about account registration.');
            return;
        }
        if ($forgot && ($this->packetId || $this->userId)) return;
        if (!$op || !isset($fields[$op])) {
            $choices=CM_FIDO_Accounts::choices($a);
            if (!$choices) {
                $this->printLine('Check account access with the sysop.');
                return;
            }
            $this->leaveScreenArtwork();
            $this->menu=[];
            $this->treeVisible=false;
            $this->loginStage='security';
            $this->securityForm=['op'=>'menu','choices'=>array_keys($choices)];
            $this->printLine('Account security');
            foreach (array_values($choices) as $i=>$text) $this->printLine(($i+1).'  '.$text);
            $this->output.='0  Return to main menu.'."\r\n".'Select a number: ';
            return;
        }
        if (in_array($op,['verify','email'],true) && $a->managed && $a->status==='active' && !$a->shared) {
            array_splice($fields[$op],1,0,['web']);
        }
        if ($op==='share' && $a->managed && $a->status==='reserved') $fields[$op]=['current','new','confirm'];
        $this->leaveScreenArtwork();
        $this->menu=[];
        $this->treeVisible=false;
        $this->loginStage='security';
        $this->securityForm=['op'=>$op,'fields'=>$fields[$op],'values'=>[],'forgot'=>$forgot];
        $this->printLine('Use a private encrypted connection. Plain Telnet is unencrypted. /ABORT cancels.');
        if (in_array('new',$fields[$op],true)) {
            $this->printLine('New password 12-72 letters and digits, upper and lower case plus a digit.');
            if ($op==='share') $this->printLine('This replaces both passwords.');
        }
        $this->securityPrompt();
    }

    private function securityPrompt(): void
    {
        $labels=['login'=>'Username','current'=>'Current terminal password','address'=>'Email address',
            'web'=>'Current WordPress password','code'=>'One-time code','new'=>'New password','confirm'=>'Confirm password'];
        $this->output.=$labels[$this->securityForm['fields'][0]].': ';
    }

    private function securityInput(string $line): void
    {
        $form=&$this->securityForm;
        if ($form['op']==='menu') {
            $choice=ctype_digit($line) && !$this->lineTooLong ? ($form['choices'][(int)$line-1]??null) : null;
            $this->securityForm=[];
            $this->loginStage='';
            if ($choice) $this->beginSecurity($choice);
            else $this->dispatch('MAIN');
            return;
        }
        $notice='Cancelled.';
        if (!$this->lineTooLong && strcasecmp(trim($line),'/ABORT')!==0 && $line!=='') {
            $field=array_shift($form['fields']);
            $form['values'][$field]=$line;
            if ($form['fields']) { $this->securityPrompt(); return; }
            $notice=CM_FIDO_Accounts::security($this->packetId,$this->userId,$this->endpoint,$form['op'],$form['values']);
        }
        $forgot=$form['forgot'];
        $this->securityForm=[];
        $this->loginStage=$forgot?'username':'';
        $this->printLine($notice);
        if ($forgot) $this->plainLoginPrompt();
        else $this->prompt();
    }
}
