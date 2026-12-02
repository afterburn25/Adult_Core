<?php

declare(strict_types=1);

namespace AdultCore\Package;

use RuntimeException;

/** Live authenticated runtime challenge; never certifies OS isolation. */
final class ProGuestCapabilityProbe
{
    // (module (func (export "evaluate") (param i32 i32 i32 i32)
    // (result i32) local.get 0 i32.const 1 i32.eq))
    private const CANARY='0061736d0100000001090160047f7f7f7f017f03020100070c01086576616c7561746500000a0901070020004101460b';

    public static function inspect(#[\SensitiveParameter] string $key,callable $transport):array
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('Guest probe is console-only.');
        $report=['schema'=>'adult-core-pro-guest-probe-v1','authenticated_runtime_verified'=>false,
            'os_isolation_verified'=>false,'production_capability_advertised'=>false,'production_ready'=>false];
        try{
            $canary=hex2bin(self::CANARY);
            $choices=[0,1];
            if(random_int(0,1)===1)$choices=array_reverse($choices);
            foreach($choices as $choice){
                $request=ProGuestProtocol::request($canary,[$choice,0,0,0],$key);
                $response=$transport($request);
                if(!is_string($response)||ProGuestProtocol::verifyResult($request,$response,$key)!==($choice===1)){
                    throw new RuntimeException('Guest runtime challenge failed.');
                }
            }
            $report['authenticated_runtime_verified']=true;
        }catch(\Throwable){
            // Never emit a secret, response bytes, or local path.
        }
        return $report;
    }
}
