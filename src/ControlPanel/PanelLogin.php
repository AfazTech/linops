<?php
declare(strict_types=1);
namespace AfazTech\LinOps\ControlPanel;

/** Generate temporary administrator links only through an already authorized SSH connection. */
final class PanelLogin
{
    public static function command(string $type): string
    {
        $command=match($type){
            'cpanel'=>'if [ -x /usr/local/cpanel/bin/whmapi1 ]; then /usr/local/cpanel/bin/whmapi1 --output=json create_user_session user=root service=whostmgrd; else /usr/local/cpanel/scripts/whmlogin; fi',
            'directadmin'=>'/usr/local/directadmin/directadmin login-url --user=admin --expiry=15m',
            default=>throw new \InvalidArgumentException('Unsupported control panel'),
        };
        // Isolate CLI output from SSH/su banners without exposing it in logs.
        return 'printf "LINOPS_PANEL_BEGIN\n"; ( '.$command.' ); status=$?; printf "\nLINOPS_PANEL_END\n"; exit "$status"';
    }

    public static function url(string $type,string $stdout,array $server,array $panel): string
    {
        if(strlen($stdout)>65536||!preg_match('/(?:^|\r?\n)LINOPS_PANEL_BEGIN\r?\n(.*?)\r?\nLINOPS_PANEL_END(?:\r?\n|$)/s',$stdout,$m))
            throw new \RuntimeException('Invalid panel response');
        $body=trim($m[1]);$url=null;
        if($type==='cpanel'&&str_starts_with($body,'{')){
            $data=json_decode($body,true,32,JSON_THROW_ON_ERROR);
            if(!is_array($data)||!in_array($data['metadata']['result']??null,[1,'1',true],true))
                throw new \RuntimeException('WHM session creation failed');
            $url=$data['data']['url']??null;
        }else{
            // The documented CLI utilities emit a single temporary URL.
            preg_match_all('~https?://[^\s<>"\x27]+~i',$body,$matches);
            if(count($matches[0])===1)$url=$matches[0][0];
        }
        if(!is_string($url)||strlen($url)>8192||preg_match('/[\x00-\x20\x7f\\\\]/',$url)||!filter_var($url,FILTER_VALIDATE_URL))
            throw new \RuntimeException('No valid HTTP or HTTPS login URL');
        $parts=parse_url($url);
        if(!is_array($parts)||!in_array(strtolower($parts['scheme']??''),['http','https'],true)||isset($parts['user'],$parts['pass'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment']))
            throw new \RuntimeException('Unsafe panel login URL');
        $normalize=static fn($host)=>strtolower(rtrim(trim((string)$host,'[]'),'.'));
        $host=$normalize($parts['host']??'');
        $allowed=array_filter(array_map($normalize,[$server['ip']??'',$server['name']??'']));
        $matchesInventory=in_array($host,$allowed,true);
        if($type!=='directadmin'&&!$matchesInventory)throw new \RuntimeException('Panel login hostname does not match server inventory');
        $scheme=strtolower($parts['scheme']);
        $port=$parts['port']??($scheme==='https'?443:80);
        $path=$parts['path']??'';
        if($type==='cpanel'){
            if($port!==($scheme==='https'?2087:2086)||!preg_match('~^/cpsess[0-9]+/login/?$~D',$path)||empty($parts['query']))
                throw new \RuntimeException('Invalid WHM login URL');
        }elseif($type==='directadmin'){
            // The authenticated SSH command returns the panel's configured port.
            // Keep the one-time token on this server even when its hostname was renamed.
            if($port<1||$port>65535||($path===''&&empty($parts['query']))||($path==='/'&&empty($parts['query'])))
                throw new \RuntimeException('Invalid DirectAdmin login URL');
            if(!$matchesInventory){
                $ip=(string)($server['ip']??'');
                if(!filter_var($ip,FILTER_VALIDATE_IP))throw new \RuntimeException('Panel login hostname does not match server inventory');
                $authority=str_contains($ip,':')?'['.$ip.']':$ip;
                $url=$scheme.'://'.$authority.(isset($parts['port'])?':'.$port:'').$path.(isset($parts['query'])?'?'.$parts['query']:'');
            }
        }else throw new \InvalidArgumentException('Unsupported control panel');
        return $url;
    }
}
