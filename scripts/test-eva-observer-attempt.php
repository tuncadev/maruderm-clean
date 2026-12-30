<?php
/** Standalone PHP fixture. Pure fixed-clock observation plus actual run() with a local fake client. */
$root = dirname(__DIR__);
require $root . '/wp-content/mu-plugins/maruderm-eva-order-sync/class-synchronizer.php';
require $root . '/wp-content/mu-plugins/maruderm-eva-order-sync/class-hold-observer.php';
$S=Maruderm_Eva_Order_Synchronizer::class;
$O=Maruderm_Eva_Hold_Observer::class;
$checks=0;
function ck(bool $okay,string $label):void { global $checks; ++$checks; if (!$okay) throw new RuntimeException($label); }
function get_option($k,$d=false){ return $GLOBALS['options'][$k]??$d; }
function update_option($k,$v,$a=null){ $GLOBALS['options'][$k]=$v; return true; }
function add_option($k,$v,$d='',$a=null){ if(isset($GLOBALS['options'][$k]))return false; $GLOBALS['options'][$k]=$v;return true; }
function wp_generate_uuid4(){ return 'synthetic-lock'; }
function maybe_serialize($v){ return serialize($v); }
function wp_cache_delete($k,$g){ return true; }
function wc_get_logger(){ return new class {function error($m,$c){/* no output */}}; }
$GLOBALS['wpdb']=new class {public $options='fixture_options';function delete($t,$where){ unset($GLOBALS['options'][$where['option_name']]);return 1; }};
final class Maruderm_Eva_Order_Client {
    function eva($method,$path){ if ($method!=='GET'||!str_starts_with($path,'/orders?')) throw new LogicException('unexpected fixture request');if($GLOBALS['throw'])throw new RuntimeException('synthetic-private@example.test');return ['data'=>[]];}
}
$now=strtotime('2026-12-30T12:00:00Z');
$iso=fn($x)=>gmdate('c',$x);
$clean=['preview'=>false,'orders'=>[]];
$known=['checked_at'=>$iso($now),'last_run'=>$clean,'last_verified_sync_at'=>$iso($now),'import_holds'=>[],'retry'=>[]];
$summary=$S::observerSummary($known,$now);
$first=$O::evaluate($summary,null,$now);
$caught=$known+['error'=>'synthetic-private@example.test'];
$after=$S::observerSummary($caught,$now+300);
$event=$O::evaluate($after,$first['state'],$now+300);
ck($first['state']['observer']==='fresh','clean initial');
ck($after['observed_sync_at']===null&&$after['latest_attempt_at']===null&&$after['latest_attempt_outcome']==='exception','legacy catch is unknown time, exception outcome');
ck($after['last_completed_sync_at']===$now&&$after['last_verified_sync_at']===$now,'historical times retained');
ck($event['state']['observer']==='unavailable'&&$event['signals']===['observer_unavailable'],'one caught exception signal');
ck(!str_contains(json_encode($after),'@'),'no private details in projection');
$catchTimed=$caught+['last_attempt_at'=>$iso($now+300),'last_completed_sync_at'=>$iso($now)];
$a=$S::observerSummary($catchTimed,$now+300);
ck($a['latest_attempt_at']===$now+300&&$a['observed_sync_at']===null,'timed catch is not observed completion');
ck($O::evaluate($a,$event['state'],$now+301)['signals']===[],'dedup catch');
$timedEvent=$O::evaluate($a,$first['state'],$now+300);
ck($timedEvent['state']['latest_attempt_seen_at']===$now+300,'failure watermark saved');
$timedSame=array_replace($known,['checked_at'=>$iso($now+300),'last_attempt_at'=>$iso($now+300),'last_completed_sync_at'=>$iso($now+300),'last_verified_sync_at'=>$iso($now+300)]);
$timedRecover=$O::evaluate($S::observerSummary($timedSame,$now+301),$timedEvent['state'],$now+301);
ck($timedRecover['state']['observer']==='unavailable'&&$timedRecover['signals']===[],'same second as failed attempt cannot recover even when older completed timestamp differs');
$late=array_replace($timedSame,['checked_at'=>$iso($now+250),'last_attempt_at'=>$iso($now+250),'last_completed_sync_at'=>$iso($now+250),'last_verified_sync_at'=>$iso($now+250)]);
$lateResult=$O::evaluate($S::observerSummary($late,$now+301),$timedEvent['state'],$now+301);
ck($lateResult['state']['observer']==='unavailable'&&$lateResult['state']['latest_attempt_seen_at']===$now+300,'out-of-order success cannot clear newer failure');
$transport=$O::evaluate([],$timedEvent['state'],$now+302);
ck($transport['state']['latest_attempt_seen_at']===$now+300,'transport outage preserves failure watermark');
$noBefore=$O::evaluate($a,null,$now+300);
ck($O::evaluate($S::observerSummary($timedSame,$now+301),$noBefore['state'],$now+301)['state']['observer']==='unavailable','same-second recovery blocked with no prior completion');
/* Verify the exact old collector whitelist loses the new ordering evidence; migrated whitelist retains it. */
$oldKeys=['open_holds','oldest_hold_age_seconds','retry_without_hold','last_verified_sync_at','observed_sync_at'];
$newKeys=array_merge($oldKeys,['latest_attempt_at','latest_attempt_outcome','last_completed_sync_at']);
$collect=static fn($s,$keys)=>['collected_utc'=>gmdate('c',$now+301)]+array_intersect_key($s,array_fill_keys($keys,true));
$oldCatch=$collect($a,$oldKeys);
$oldSame=$collect($S::observerSummary($timedSame,$now+301),$oldKeys);
$oldEvent=$O::evaluate($oldCatch,$first['state'],$now+300);
ck($O::evaluate($oldSame,$oldEvent['state'],$now+301)['state']['observer']==='fresh','old whitelist loses failed-attempt ordering evidence');
$newCatch=$collect($a,$newKeys);
$newSame=$collect($S::observerSummary($timedSame,$now+301),$newKeys);
ck(array_keys($newCatch)===array_merge(['collected_utc'],$newKeys)&&!str_contains(json_encode($newCatch),'@'),'migrated whitelist exact fields only');
$newEvent=$O::evaluate($newCatch,$first['state'],$now+300);
ck($O::evaluate($newSame,$newEvent['state'],$now+301)['state']['observer']==='unavailable','migrated collector preserves watermark through same-second result');


$empty=$known+['error'=>''];
ck($S::observerSummary($empty,$now+300)['latest_attempt_outcome']==='exception','empty exception text still failure');
$same=$known+['last_attempt_at'=>$iso($now),'last_completed_sync_at'=>$iso($now)];
$r=$O::evaluate($S::observerSummary($same,$now+300),$event['state'],$now+300);
ck($r['state']['observer']==='unavailable'&&$r['signals']===[],'same-second completion cannot recover');
$recovered=array_replace($same,['checked_at'=>$iso($now+600),'last_attempt_at'=>$iso($now+600),'last_completed_sync_at'=>$iso($now+600),'last_verified_sync_at'=>$iso($now+600)]);
$r=$O::evaluate($S::observerSummary($recovered,$now+600),$event['state'],$now+600);
ck($r['state']['observer']==='fresh'&&$r['signals']===['observer_recovered']&&$r['state']['holds']==='clear','later clean recovery');
$newer=$r['state'];
foreach([0,$now+100000,'bogus'] as $corrupt){
 $saved=$event['state'];$saved['latest_attempt_seen_at']=$corrupt;
 $validRecovery=$O::evaluate($S::observerSummary($recovered,$now+600),$saved,$now+600);
 ck($validRecovery['state']['observer']==='fresh'&&$validRecovery['state']['latest_attempt_seen_at']===$now+600,'invalid persisted watermark falls back to valid completed timestamp');
}
$corruptPrior=$event['state'];$corruptPrior['observed_sync_at']=$now+100000;$corruptPrior['latest_attempt_seen_at']=$now+200000;
ck($O::evaluate($S::observerSummary($recovered,$now+600),$corruptPrior,$now+600)['state']['observer']==='fresh','future persisted timestamps cannot permanently poison recovery');
$olderCatch=$O::evaluate($a,$newer,$now+601);
ck($olderCatch['state']===$newer&&$olderCatch['signals']===[],'older exception cannot interrupt newer clean observation');
$latchedNewer=array_replace($newer,['holds'=>'aging','retry'=>'sustained','hold_signal_open'=>true,'retry_signal_open'=>true,'consecutive_retry_checks'=>2]);
$ignoredClear=$O::evaluate($S::observerSummary($timedSame,$now+601),$latchedNewer,$now+601);
ck($ignoredClear['state']===$latchedNewer&&$ignoredClear['signals']===[],'older zero preserves active incidents and retry streak exactly');
$agedLatched=$O::evaluate($a,$latchedNewer,$now+1501);
ck($agedLatched['state']['observer']==='stale'&&$agedLatched['state']['hold_signal_open']&&$agedLatched['state']['retry_signal_open']&&$agedLatched['state']['consecutive_retry_checks']===0,'old packet aging resets streak without clearing incidents');
$lostTransport=$O::evaluate([],$latchedNewer,$now+601);
ck($lostTransport['state']['observer']==='unavailable'&&$lostTransport['state']['hold_signal_open']&&$lostTransport['state']['retry_signal_open'],'unavailable transport preserves latches');
$olderSuccess=$O::evaluate($S::observerSummary($timedSame,$now+601),$newer,$now+601);
ck($olderSuccess['state']===$newer&&$olderSuccess['signals']===[],'older success cannot alter newer clean observation');
$dupNewer=$O::evaluate($S::observerSummary($recovered,$now+601),$olderCatch['state'],$now+601);
ck($dupNewer['state']===$newer&&$dupNewer['signals']===[],'duplicate newer clean remains fresh after delayed exception');
$atBoundary=$O::evaluate($a,$newer,$now+1500);
ck($atBoundary['state']===$newer&&$atBoundary['signals']===[],'older packet does not age out at exact threshold');
$pastBoundary=$O::evaluate($a,$newer,$now+1501);
ck($pastBoundary['state']['observer']==='stale'&&$pastBoundary['signals']===['observer_stale'],'old packet ages prior fresh result to stale exactly once');
$staleAgain=$O::evaluate($a,$pastBoundary['state'],$now+1502);
ck($staleAgain['state']['observer']==='stale'&&$staleAgain['signals']===[],'stale old packet deduplicated');
$invalidOld=$a;$invalidOld['latest_attempt_outcome']='invalid';$invalid=$O::evaluate($invalidOld,$newer,$now+601);
ck($invalid['state']['observer']==='unavailable','malformed older packet is not ignored');
$malformedObserved=$a;$malformedObserved['observed_sync_at']='not-an-int';
ck($O::evaluate($malformedObserved,$newer,$now+601)['state']['observer']==='unavailable','malformed older exception observation is not ignored');

$partial=array_replace($same,['checked_at'=>$iso($now+300),'last_attempt_at'=>$iso($now+300),'last_run'=>['preview'=>false,'orders'=>[],'collection_interrupted'=>true]]);
$p=$S::observerSummary($partial,$now+300);
ck($p['latest_attempt_outcome']==='interrupted'&&$p['observed_sync_at']===null&&$p['last_completed_sync_at']===$now,'partial history');
$bad=array_replace($recovered,['last_run'=>['preview'=>false,'orders'=>[['action'=>'error']]],'last_verified_sync_at'=>$iso($now)]);
$b=$S::observerSummary($bad,$now+600);
ck($b['latest_attempt_outcome']==='completed_with_errors'&&$b['observed_sync_at']===$now+600&&$b['last_verified_sync_at']===$now,'row error remains completed evidence');
foreach([
 ['last_attempt_at'=>$iso($now+601)],
 ['last_attempt_at'=>$iso($now+599)],
 ['last_attempt_at'=>'2026-02-30T00:00:00+00:00'],
 ['last_attempt_at'=>'2026-12-31T12:10:00+25:00'],
 ['last_attempt_at'=>'2027-01-03T15:10:00+99:00'],
 ['last_attempt_at'=>'2026-12-31T02:11:00+14:01'],
 ['last_completed_sync_at'=>$iso($now)],
 ['last_completed_sync_at'=>'invalid'],
 ['checked_at'=>$iso($now+601)],
] as $changes){ $x=$S::observerSummary(array_replace($recovered,$changes),$now+600);ck($x['observed_sync_at']===null,'invalid or inconsistent timestamp'); }
foreach(['2026-12-31T13:10:00+25:00','2027-01-03T15:10:00+99:00','2026-12-31T02:11:00+14:01','2026-12-30T13:10:00+00:60','2026-12-29T11:10:00-25:00'] as $at){
 $invalid=array_replace($recovered,['checked_at'=>$at,'last_attempt_at'=>$at,'last_completed_sync_at'=>$at,'last_verified_sync_at'=>$at]);
 $badOffset=$S::observerSummary($invalid,$now+600);
 ck($badOffset['observed_sync_at']===null&&$badOffset['last_verified_sync_at']===null,'malformed offset rejected even when all evidence fields agree');
}
foreach(['2026-12-31T02:10:00+14:00','2026-12-30T14:10:00+02:00','2026-12-29T22:10:00-14:00','2026-12-30T12:10:00Z'] as $at){
 $valid=array_replace($recovered,['checked_at'=>$at,'last_attempt_at'=>$at,'last_completed_sync_at'=>$at,'last_verified_sync_at'=>$at]);
 ck($S::observerSummary($valid,$now+600)['observed_sync_at']===$now+600,'valid ISO offset retains same UTC time');
}
$older=array_replace($catchTimed,['last_attempt_at'=>$iso($now-1)]);
ck($S::observerSummary($older,$now+300)['latest_attempt_at']===null,'out-of-order exception timestamp unknown');
$future=array_replace($catchTimed,['last_attempt_at'=>$iso($now+301)]);
ck($S::observerSummary($future,$now+300)['latest_attempt_at']===null,'future exception timestamp unknown');
$latched=$first['state'];$latched['hold_signal_open']=true;$latched['retry_signal_open']=true;
$l=$O::evaluate($a,$latched,$now+300);
ck($l['state']['hold_signal_open']&&$l['state']['retry_signal_open']&&$l['state']['consecutive_retry_checks']===0,'exception preserves latched incidents and resets streak');
ck($O::evaluate($S::observerSummary($known,$now+901),$first['state'],$now+901)['state']['observer']==='stale','stale unchanged');
/* Exercise exact run() path with empty local fake list and simulated exception; no external functions. */
$GLOBALS['options']=[$S::ENABLED=>true,$S::SINCE=>'2026-12-01T00:00:00Z'];
$GLOBALS['throw']=false;$runner=new $S();$runner->run();$state=$GLOBALS['options'][$S::STATE];
ck(isset($state['last_attempt_at'],$state['last_completed_sync_at'],$state['last_verified_sync_at'])&&!isset($state['error']),'real run clean persistence');
$GLOBALS['throw']=true;$runner->run();$failed=$GLOBALS['options'][$S::STATE];
ck(array_key_exists('error',$failed)&&$failed['last_run']===$state['last_run']&&$failed['last_completed_sync_at']===$state['last_completed_sync_at']&&$failed['last_verified_sync_at']===$state['last_verified_sync_at'],'real catch preserves historical evidence');
ck($S::observerSummary($failed,time())['latest_attempt_outcome']==='exception','real catch projection');
$GLOBALS['options']['maruderm_eva_order_sync_lock']=['owner'=>'already-running','expires'=>time()+3600];
$GLOBALS['throw']=false;$runner->run();
ck($GLOBALS['options'][$S::STATE]===$failed,'lock skip does not fabricate attempt');
unset($GLOBALS['options']['maruderm_eva_order_sync_lock']);$runner->run();$next=$GLOBALS['options'][$S::STATE];
ck(!array_key_exists('error',$next)&&$S::observerSummary($next,time())['latest_attempt_outcome']==='completed_clean','real recovery clears exception');
echo "EVA observer attempt: $checks checks passed\n";
