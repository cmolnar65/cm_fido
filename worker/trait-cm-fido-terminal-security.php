<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

trait CM_FIDO_Terminal_Security
{
    private array $securityForm=[];
    private bool $restoreRecoveryLogin = false;
    private static ?string $mailRoot = null;
    private ?CM_FIDO_Terminal_Mail_Job $mailJob = null;

    public static function enableMailWorkers(string $root): void
    {
        require_once __DIR__.'/class-cm-fido-terminal-mail-job.php';
        self::$mailRoot = $root;
    }

    private function startMailJob(string $email,string $code): bool
    {
        try {
            $this->mailJob = new CM_FIDO_Terminal_Mail_Job(self::$mailRoot,$email,$code);
            return true;
        } catch (Throwable $error) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational failure only. Keep diagnostics off the protocol stream and omit secrets.
            error_log('Terminal verification mail worker unavailable');
            return false;
        }
    }

    private function pollMailJob(): void
    {
        $sent = $this->mailJob->poll();
        if ($sent === null) return;
        $this->mailJob = null;
        $this->finishSecurity(false, $sent ? $this->securityForm['notice']
            : 'Could not confirm email delivery. Try again later or contact the sysop.');
    }

    private int $maskColumns = 0;

    private function passwordEntry(): bool
    {
        return $this->loginStage === 'password' || str_starts_with($this->loginStage, 'change-')
            || ($this->loginStage === 'application' && in_array($this->applicationField, ['password', 'confirm'], true))
            || ($this->loginStage === 'security'
                && in_array($this->securityForm['fields'][0] ?? '', ['current', 'web', 'new', 'confirm'], true));
    }

    private function passwordFeedback(bool $submitted = false): void
    {
        // Cycle within a short field so long entries cannot overwrite the next row of login art.
        $limit = 24;
        if ($this->ansiLoginActive) {
            $limit = max(1, min($limit, CM_FIDO_Telnet_Login_Screen::COLUMNS
                - $this->station['ansi_login']['positions']['password']['column'] - strlen('Password: ')));
        } elseif ($this->applicationField === 'password' || $this->loginStage === 'change-new') {
            $limit = 8;
        }
        $length = !$submitted && $this->effectiveDisplay() === 'UTF8' ? preg_match_all('/\\X/u', $this->line) : strlen($this->line);
        if ($length === false) {
            return; // Wait for a complete UTF-8 character.
        }
        $width = $length ? ($submitted ? min(8, $limit) : 1 + ($length - 1) % $limit) : 0;
        $delta = $width - $this->maskColumns;
        $this->output .= $delta < 0 ? str_repeat("\x08 \x08", -$delta) : str_repeat('*', $delta);
        $this->maskColumns = $width;
    }

    public function secretInput(): bool
    {
        // Only the address prompt uses normal line editing. Mask credentials and codes by default.
        if ($this->loginStage === 'security') {
            return ($this->securityForm['fields'][0] ?? null) !== 'address';
        }
        return $this->passwordEntry();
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
        if ($op === 'activate') {
            $this->printLine('Activate your WordPress web login. Your terminal password stays unchanged.');
            $this->printLine('Enter your current terminal password, then choose a different web password.');
        }
        if (in_array('new',$fields[$op],true)) {
            $minimum = CM_FIDO_Terminal_Callers::passwordMinimum();
            $this->printLine("New password must be $minimum-72 characters. Use only A-Z, a-z and 0-9.");
            $this->printLine('Include an uppercase letter, a lowercase letter and a digit.');
            if ($op==='share') $this->printLine('This replaces both passwords.');
        }
        $this->securityPrompt();
    }

    private function securityPrompt(): void
    {
        $labels=['login'=>'Username','current'=>'Current terminal password','address'=>'Email address',
            'web'=>'Current WordPress password','code'=>'One-time code','new'=>'New password','confirm'=>'Confirm password'];
        if ($this->securityForm['op'] === 'activate') {
            $labels['new'] = 'New WordPress web password';
            $labels['confirm'] = 'Confirm WordPress web password';
        }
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
        if ($this->lineTooLong || strcasecmp(trim($line),'/ABORT')===0 || $line==='') {
            $this->finishSecurity($form['forgot'],'Cancelled.');
            return;
        }
        $field=array_shift($form['fields']);
        $form['values'][$field]=$line;
        if ($field === 'address') {
            if ($form['op'] === 'verify') {
                $this->printLine('Email address received. Checking request...');
                if (self::$mailRoot !== null) {
                    // Let the worker flush the acknowledgement before checking credentials.
                    $form['submitted'] = true;
                    return;
                }
            } else {
                $this->printLine('Email address received.');
            }
        }
        if ($form['fields']) { $this->securityPrompt(); return; }
        $this->submitSecurity();
    }

    private function submitSecurity(): void
    {
        $form=$this->securityForm;
        $this->securityForm=[];
        $notice=CM_FIDO_Accounts::security($this->packetId,$this->userId,$this->endpoint,$form['op'],$form['values'],
            self::$mailRoot !== null ? Closure::fromCallable([$this,'startMailJob']) : null);
        if ($this->mailJob !== null && $form['forgot']) {
            // Do not disclose which recovery requests have an eligible address.
            $this->mailJob->detach();
            $this->mailJob = null;
        }
        if ($this->mailJob !== null) {
            $this->securityForm=['notice'=>$notice];
            $this->printLine('Sending verification code. Please wait up to 30 seconds.');
            return;
        }
        $this->finishSecurity($form['forgot'],$notice);
    }

    private function finishSecurity(bool $forgot,string $notice): void
    {
        $this->securityForm=[];
        $this->loginStage=$forgot?'username':'';
        if ($forgot) {
            // The submitted line can still contain the password confirmation.
            $this->line = '';
            $restore = $this->restoreRecoveryLogin;
            $this->restoreRecoveryLogin = false;
            if ($restore && $this->loginScreenFits()) {
                $this->ansiLoginActive = true;
                $this->drawAnsiLogin(false, $notice);
                return;
            }
        }
        $this->printLine($notice);
        if ($forgot) $this->plainLoginPrompt();
        else $this->prompt();
    }
}
