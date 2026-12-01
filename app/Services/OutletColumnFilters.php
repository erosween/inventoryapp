<?php
namespace App\Services;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class OutletColumnFilters {
 public const TEXT=['id_outlet','nama_outlet','kecamatan','sf','tap','pjp','kategori_outlet'];
 public const GROUPS=['st_sa','st_pv','cvm','super_seru','comsak','hot_promo','renewal_byu','biometrik'];
 public function keys():array { $keys=self::TEXT;foreach(self::GROUPS as $g)foreach(['fm1','m1','mtd','gap','mom_pct']as$p)$keys[]=$g.'_'.$p;return [...$keys, ...array_keys(OutletConsignmentQuantities::COLUMNS)]; }
 public function options(Request $r):array {
  $o=$r->validate(['columns'=>'nullable|array|max:48','columns.*'=>'array|min:1|max:100','columns.*.*'=>'nullable|string|max:5000','exclude'=>'nullable|array|max:48','exclude.*'=>'array|min:1|max:100','exclude.*.*'=>'nullable|string|max:5000','sort'=>'nullable|string','direction'=>'nullable|in:asc,desc']);
  foreach(['columns','exclude']as$mode)foreach($o[$mode]??[]as$key=>$values){$this->check($key);$o[$mode][$key]=array_map(fn($v)=>(string)$v,$values);}
  if(!empty($o['sort']))$this->check($o['sort']);return $o;
 }
 public function check(string $key):void {if(!in_array($key,$this->keys(),true))throw ValidationException::withMessages(['column'=>'Kolom tidak valid.']);}
 public function query($base,Carbon $cutoff,array $options,?string $facet=null){
  $needed=array_merge(array_keys($options['columns']??[]),array_keys($options['exclude']??[]),array_filter([$options['sort']??null,$facet]));
  $consignmentColumns = array_intersect($needed, array_keys(OutletConsignmentQuantities::COLUMNS));
  $numeric=array_diff($needed,self::TEXT,$consignmentColumns)!==[];
  $q=$base->select(array_map(fn($c)=>'outlet.'.$c,self::TEXT));
  if($numeric){
   $outletId = DB::raw('CAST(outlet.id_outlet AS '.(DB::getDriverName()==='sqlite'?'TEXT':'CHAR').')');
   $start=$cutoff->copy()->startOfMonth();$prev=$start->copy()->subMonth();$end=$prev->copy()->endOfMonth();$compare=\App\Support\OutletReportPeriod::previousEnd($cutoff);
   $salesNeeded = collect($needed)->contains(fn($key)=>str_starts_with($key,'st_'));
   if ($salesNeeded) {
   $nota=app(OutletNotaSales::class);
   $q->leftJoinSub($nota->totals($start,$cutoff),'k',fn($j)=>$j->on('k.id_outlet','=',$outletId));
   $q->leftJoinSub($nota->totals($prev,$end,null,true),'hf',fn($j)=>$j->on('hf.id_outlet','=',$outletId));
   $q->leftJoinSub($nota->totals($prev,$compare,null,true),'hp',fn($j)=>$j->on('hp.id_outlet','=',$outletId));
   }
   $metricMonth=[$start->toDateString(),$start->copy()->endOfMonth()->toDateString()];
   foreach(self::GROUPS as$g){
    $groupKeys=array_map(fn($period)=>$g.'_'.$period,['fm1','m1','mtd','gap','mom_pct']);
    if(array_intersect($needed,$groupKeys)===[])continue;
    if(str_starts_with($g,'st_')){$p=substr($g,3);$fm="COALESCE(hf.{$p},0)";$m1="COALESCE(hp.{$p},0)";$m="COALESCE(k.$p,0)";}
    elseif($g==='biometrik'){
     $bioPeriods=DB::table('surya_biometrik')->whereBetween('metric_date',[$prev->toDateString(),$cutoff->toDateString()])->select('id_outlet')
      ->selectRaw('SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN bio_m ELSE 0 END) AS bio_fm1',[$prev->toDateString(),$end->toDateString()])
      ->selectRaw('SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN bio_m ELSE 0 END) AS bio_m1',[$prev->toDateString(),$compare->toDateString()])
      ->selectRaw('SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN bio_m ELSE 0 END) AS bio_mtd',[$start->toDateString(),$cutoff->toDateString()])->groupBy('id_outlet');
     $q->leftJoinSub($bioPeriods,'b',fn($j)=>$j->on('b.id_outlet','=',$outletId));
     $fm='COALESCE(b.bio_fm1,0)';$m1='COALESCE(b.bio_m1,0)';$m='COALESCE(b.bio_mtd,0)';
    }else{
     $column=['super_seru'=>'super_seru','renewal_byu'=>'byu'][$g]??$g;
     if(!isset($cvmPeriods)){
      $cvmPeriods=app(OutletCvmReport::class)->outletPeriodsQuery($cutoff,['cvm','super_seru','comsak','hot_promo','byu']);
      $q->leftJoinSub($cvmPeriods,'c',fn($j)=>$j->on('c.id_outlet','=',$outletId));
     }
     $fm="c.{$column}_fm1";$m1="c.{$column}_m1";$m="c.{$column}_mtd";
    }
    $q->selectRaw("$fm AS {$g}_fm1, $m1 AS {$g}_m1, $m AS {$g}_mtd, ($m-$m1) AS {$g}_gap, CASE WHEN $m1=0 THEN NULL ELSE ROUND((1.0*$m/$m1-1)*100,1) END AS {$g}_mom_pct");
   }
  }
  if ($consignmentColumns !== []) {
   $consignments = app(OutletConsignmentQuantities::class)->query();
   if ($consignments !== null) {
    $outletId = DB::raw('CAST(outlet.id_outlet AS '.(DB::getDriverName()==='sqlite'?'TEXT':'CHAR').')');
    $q->leftJoinSub($consignments, 'titip', fn ($join) => $join->on('titip.id_outlet', '=', $outletId));
   }
   foreach ($consignmentColumns as $column) {
    $q->selectRaw($consignments === null ? "0 AS $column" : "COALESCE(titip.$column, 0) AS $column");
   }
  }
  $q=DB::query()->fromSub($q,'detail');
  foreach(['columns','exclude']as$mode)foreach($options[$mode]??[]as$key=>$values){$expr=$this->expression($key);$q->whereRaw($expr.($mode==='columns'?' IN (':' NOT IN (').implode(',',array_fill(0,count($values),'?')).')',$values);}
  return $q;
 }
 public function expression(string $key):string {$this->check($key);return "COALESCE(CAST(`$key` AS ".(DB::getDriverName()==='sqlite'?'TEXT':'CHAR')."),'')";}
 public function order($q,array $options){$sort=$options['sort']??'nama_outlet';$this->check($sort);return $q->orderByRaw("CASE WHEN `$sort` IS NULL THEN 1 ELSE 0 END")->orderBy($sort,$options['direction']??'asc')->orderBy('id_outlet');}
}
