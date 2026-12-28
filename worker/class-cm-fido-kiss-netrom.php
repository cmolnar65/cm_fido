<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { defined('ABSPATH') || exit; }

require_once __DIR__.'/cm-fido-netrom-route-engine.php';
require_once __DIR__.'/class-cm-fido-netrom-transit.php';
require_once __DIR__.'/class-cm-fido-netrom-nodes-pacer.php';
require_once __DIR__.'/cm-fido-ax25-frame.php';

/** Each enabled KISS channel owns its own classic NET/ROM table, transit queue and schedule. */
final class CM_FIDO_KISS_NETROM
{
    private CM_FIDO_NETROM_Route_Engine $routes;
    private CM_FIDO_NETROM_Nodes_Pacer $pacer;
    private CM_FIDO_NETROM_Transit $transit;
    private array $peers;
    private float $nextBroadcast=0;
    private int $expireAt=0;
    private int $lastBroadcast=0;
    public const MAX_ADVERTISED_ROUTES=25;
    private int $entriesPerFrame;
    private int $maxRoutes;
    private int $refresh;

    public function __construct(private string $local,private int $port,array $card,private string $alias,private $log)
    {
        $this->peers=array_fill_keys(array_diff($card['netrom_peers'],[$local]),true);
        $this->entriesPerFrame=max(1,min(11,intdiv((int)$card['paclen']-7,21)));
        $this->maxRoutes=max(0,min(self::MAX_ADVERTISED_ROUTES,(int)($card['netrom_advertise'] ?? self::MAX_ADVERTISED_ROUTES)));
        $fragments=max(1,intdiv($this->maxRoutes+$this->entriesPerFrame-1,$this->entriesPerFrame));
        // Leave at least half of the potential update slots free even at the configured cap.
        $this->refresh=max(1800,count($this->peers)*$fragments*30);
        $this->routes=new CM_FIDO_NETROM_Route_Engine($local,(int)$card['quality'],min(85,(int)$card['quality']),
            (int)ceil($this->refresh/60),5,$alias,$port,256);
        $this->transit=new CM_FIDO_NETROM_Transit($local,$alias,false,$log);
        $this->pacer=new CM_FIDO_NETROM_Nodes_Pacer(15,$this->refresh);
    }

    public function peers(): array { return $this->peers; }

    public function nodes(): array { return $this->routes->nodeEntries(); }

    public function resetTransport(): void
    {
        $this->transit=new CM_FIDO_NETROM_Transit($this->local,$this->alias,false,$this->log);
    }

    public function receiveNodes(array $frame): bool
    {
        return ($frame['address_count'] ?? 0)===2 && isset($this->peers[$frame['source'] ?? ''])
            && $this->routes->handle($frame,$frame['source']);
    }

    public function receiveData(string $peer,string $payload,bool $busy=false): void
    {
        if (isset($this->peers[$peer])) $this->transit->receive($peer,$payload,$busy);
    }

    /** Called after established-link work. Add at most one directed NODES submission per 15 seconds per port. */
    public function tick(float $clock,int $wall,CM_FIDO_AX25_Link_Engine $link,array $busy,array $scheduled,callable $send): void
    {
        if ($wall >= $this->expireAt) {
            $this->routes->expire($wall);
            $this->expireAt=$wall+15;
        }
        $transitBusy=$this->transit->busy();
        $this->transit->tick($this->routes,$link,$this->peers,$busy,$scheduled,$send);
        if ($busy || $transitBusy || $clock<$this->nextBroadcast) return;
        foreach (array_keys($this->peers) as $peer) {
            if ($link->isConnecting($peer) || ($link->isConnected($peer) && !$link->transitWindowReady($peer))) return;
        }
        $this->pacer->tick($wall,$this->peers,
            fn(string $peer): array => $this->routes->nodesBroadcastPayloads($peer,$this->entriesPerFrame,0,0,$wall,$this->peers,$this->maxRoutes),
            function (array $item) use ($send,$clock,$wall): bool {
                $this->nextBroadcast=$clock+15;
                $frame=cm_fido_ax25_encode_address($item['peer'],false).cm_fido_ax25_encode_address($this->local,true)
                    ."\x03\xCF".$item['payload'];
                $sent=$send($item['peer'],$frame);
                if ($sent) $this->lastBroadcast=$wall;
                return $sent;
            },false,1);
    }

    public function status(): array
    {
        $next=[];
        foreach ($this->peers as $peer=>$_) $next[$peer]=$this->pacer->nextEligible((string)$peer);
        return ['port'=>$this->port,'next'=>$next,'last_submitted'=>$this->lastBroadcast,'nodes'=>$this->nodes(),
            'max_advertised'=>$this->maxRoutes,'refresh_seconds'=>$this->refresh];
    }
}
