<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use App\Services\OutletColumnFilters;
use Illuminate\Http\Request;
use Carbon\Carbon;
class OutletColumnFiltersTest extends TestCase {
 protected function setUp():void{
  parent::setUp();config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']);DB::purge('sqlite');
  Schema::create('appsdumais',function(Blueprint$t){foreach(OutletColumnFilters::TEXT as$c)$t->string($c)->nullable();});
  Schema::create('denom',function(Blueprint$t){$t->string('iddenom');$t->string('product_group');});
  foreach(['keluarsf','mobile_penjualan']as$table)Schema::create($table,function(Blueprint$t){$t->string('id_outlet');$t->string('iddenom');$t->date('tgl');$t->integer('qty');$t->string('status')->nullable();});
  Schema::create('surya_outlet_sales_history',function(Blueprint$t){$t->string('id_outlet');$t->date('transaction_date');$t->integer('sa');$t->integer('pv');});
  foreach(['surya_trx_cvm'=>['ss','cvm','hot_promo','comsak'],'surya_biometrik'=>['bio']]as$table=>$metrics)Schema::create($table,function(Blueprint$t)use($metrics){$t->string('id_outlet')->unique();$t->date('metric_date')->default('2026-10-26');$t->string('uploaded_metrics')->nullable();foreach($metrics as$m)foreach(['fm1','m1','m']as$p)$t->integer($m.'_'.$p)->default(0);});
  foreach([['A','DUMAI'],['B','DUMAI'],['C','DURI']]as[$id,$tap])DB::table('appsdumais')->insert(['id_outlet'=>$id,'nama_outlet'=>'Outlet '.$id,'tap'=>$tap,'sf'=>'SF '.$tap,'pjp'=>'Senin']);
  DB::table('denom')->insert(['iddenom'=>'V1','product_group'=>'PV']);
  DB::table('keluarsf')->insert(['id_outlet'=>'A','iddenom'=>'V1','tgl'=>'2026-10-23','qty'=>10]);
  foreach([['approved',5],['pending',999]]as[$status,$qty])DB::table('mobile_penjualan')->insert(['id_outlet'=>'A','iddenom'=>'V1','tgl'=>'2026-10-24','qty'=>$qty,'status'=>$status]);
  DB::table('surya_outlet_sales_history')->insert([['id_outlet'=>'A','transaction_date'=>'2026-09-24','sa'=>1,'pv'=>20],['id_outlet'=>'A','transaction_date'=>'2026-09-29','sa'=>1,'pv'=>10]]);
  DB::table('surya_trx_cvm')->insert([['id_outlet'=>'A','cvm_fm1'=>8,'cvm_m1'=>4,'cvm_m'=>2],['id_outlet'=>'B','cvm_fm1'=>8,'cvm_m1'=>4,'cvm_m'=>10],['id_outlet'=>'C','cvm_fm1'=>8,'cvm_m1'=>4,'cvm_m'=>999]]);
 }
 private function query(array$o,?string$facet=null){$s=app(OutletColumnFilters::class);return $s->query(DB::table('appsdumais as outlet')->where('outlet.tap','DUMAI'),Carbon::parse('2026-10-26'),$o,$facet);}
 public function test_all_cvm_mtd_filters_use_the_selected_month_and_tap_scope():void
 {
  $metrics=['cvm','super_seru','comsak','hot_promo','insak','byu'];
  Schema::create('surya_outlet_cvm',function(Blueprint $table) use ($metrics){
   $table->string('id_outlet');$table->date('transaction_date');
   foreach($metrics as $metric)$table->integer($metric);
  });
  foreach([['A','2026-09-29',100],['A','2026-10-24',7],['B','2026-10-24',2],['C','2026-10-24',99],['B','2026-11-01',500]] as [$id,$date,$qty]){
   DB::table('surya_outlet_cvm')->insert(['id_outlet'=>$id,'transaction_date'=>$date]+array_fill_keys($metrics,$qty));
  }
  $report=app(\App\Services\OutletCvmReport::class);
  $this->assertSame('2026-10-24',$report->outletPeriodCutoff(Carbon::parse('2026-10-26'))->toDateString());
  $this->assertSame('2026-12-15',$report->outletPeriodCutoff(Carbon::parse('2026-12-15'))->toDateString());
  foreach(['cvm','super_seru','comsak','hot_promo','insak','renewal_byu'] as $group){
   $key=$group.'_mtd';$options=['sort'=>$key,'direction'=>'desc'];
   $this->assertSame(['A','B'],app(OutletColumnFilters::class)->order($this->query($options),$options)->pluck('id_outlet')->all());
   $this->assertSame(['A'],$this->query(['columns'=>[$key=>['7']]])->pluck('id_outlet')->all());
  }
  DB::table('appsdumais')->update(['pjp'=>'UNMAPPING']);
  DB::table('surya_outlet_cvm')->insert(['id_outlet'=>'C','transaction_date'=>'2026-09-30']+array_fill_keys($metrics,5));
  $controller=app(\App\Http\Controllers\MonitaDumaiController::class);
  $base=new \ReflectionMethod($controller,'outletDetailBaseQuery');
  $cutoff=Carbon::parse('2026-10-26');
  $scoped=$base->invoke($controller,['DUMAI'],'','','','',$cutoff);
  $service=app(OutletColumnFilters::class);
  $this->assertSame(['A'],$service->query($scoped,$cutoff,['columns'=>['cvm_fm1'=>['100']]],null,true)->pluck('id_outlet')->all());
  $this->assertSame(['A'],$scoped->pluck('outlet.id_outlet')->all());
 }
 public function test_biometric_mtd_filter_keeps_outlets_without_previous_activity():void
 {
  DB::table('surya_biometrik')->insert([
   ['id_outlet'=>'A','bio_fm1'=>0,'bio_m'=>7],
   ['id_outlet'=>'B','bio_fm1'=>4,'bio_m'=>2],
   ['id_outlet'=>'C','bio_fm1'=>0,'bio_m'=>99],
  ]);
  $options=['sort'=>'biometrik_mtd','direction'=>'desc'];
  $service=app(OutletColumnFilters::class);
  $this->assertSame(['A','B'],$service->order($this->query($options),$options)->pluck('id_outlet')->all());
  $this->assertSame(['A'],$this->query(['columns'=>['biometrik_mtd'=>['7']]])->pluck('id_outlet')->all());
 }
 public function test_st_mtd_filters_use_period_totals_and_tap_scope():void
 {
  Schema::create('surya_outlet_nota_backfill',function(Blueprint $table){
   $table->string('id_outlet');$table->date('transaction_date');$table->integer('sa');$table->integer('pv');
  });
  DB::table('surya_outlet_nota_backfill')->insert([
   ['id_outlet'=>'A','transaction_date'=>'2026-10-24','sa'=>8,'pv'=>50],
   ['id_outlet'=>'B','transaction_date'=>'2026-10-25','sa'=>2,'pv'=>10],
   ['id_outlet'=>'C','transaction_date'=>'2026-10-25','sa'=>99,'pv'=>999],
   ['id_outlet'=>'A','transaction_date'=>'2026-10-27','sa'=>40,'pv'=>400],
  ]);
  foreach(['st_sa_mtd'=>'8','st_pv_mtd'=>'50'] as $key=>$value){
   $options=['sort'=>$key,'direction'=>'desc'];
   $this->assertSame(['A','B'],app(OutletColumnFilters::class)->order($this->query($options),$options)->pluck('id_outlet')->all());
   $this->assertSame(['A'],$this->query(['columns'=>[$key=>[$value]]])->pluck('id_outlet')->all());
  }
 }
 public function test_category_filter_sort_and_export_follow_uploaded_master():void{
  DB::table('appsdumais')->where('id_outlet','A')->update(['kategori_outlet'=>'Top 20 TAP']);
  DB::table('appsdumais')->where('id_outlet','B')->update(['kategori_outlet'=>'Reguler']);
  $rows=$this->query(['columns'=>['kategori_outlet'=>['Top 20 TAP']]])->get();
  $this->assertSame(['A'],$rows->pluck('id_outlet')->all());
  $s=app(OutletColumnFilters::class);
  $this->assertSame(['B','A'],$s->order($this->query([]),['sort'=>'kategori_outlet','direction'=>'asc'])->pluck('id_outlet')->all());
  $export=new \App\Exports\SuryaOutletDetailExport(collect());
  $this->assertSame(['Hari PJP','Kategori Outlet','ST SA FM1'],array_slice($export->headings(),5,3));
  $row=$rows->first();foreach(OutletColumnFilters::GROUPS as $g)foreach(['fm1','m1','mtd','gap','mom_pct']as$p)$row->{$g.'_'.$p}=0;
  $this->assertSame('Top 20 TAP',$export->map($row)[6]);
 }
 public function test_numeric_sort_filters_before_pagination_and_enforces_scope():void{
  $s=app(OutletColumnFilters::class);$o=['sort'=>'cvm_mtd','direction'=>'desc'];$q=$s->order($this->query($o),$o);$this->assertSame('B',$q->paginate(1)->first()->id_outlet);
  $rows=$this->query(['columns'=>['cvm_gap'=>['-2']]])->get();$this->assertSame(['A'],$rows->pluck('id_outlet')->all());
  $a=$this->query(['sort'=>'st_pv_mtd'])->where('id_outlet','A')->first();$this->assertSame(15,(int)$a->st_pv_mtd);$this->assertSame(20,(int)$a->st_pv_m1);$this->assertSame(30,(int)$a->st_pv_fm1);$this->assertSame(-25.0,(float)$a->st_pv_mom_pct);
  $this->assertSame(['B'],$this->query(['exclude'=>['cvm_mtd'=>['2']]])->get()->pluck('id_outlet')->all());
 }
 public function test_text_blank_and_combined_filters():void{
  $this->assertSame(2,$this->query(['columns'=>['kecamatan'=>['']]])->count());
  $this->assertSame(['A'],$this->query(['columns'=>['id_outlet'=>['A'],'cvm_mtd'=>['2']]])->get()->pluck('id_outlet')->all());
  $this->assertSame(0,$this->query(['columns'=>['id_outlet'=>['C']]])->count());
 }
 public function test_invalid_headers_and_direction_are_rejected():void{
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  app(OutletColumnFilters::class)->options(Request::create('/','GET',['sort'=>'id_outlet; DROP TABLE appsdumais']));
 }
}
