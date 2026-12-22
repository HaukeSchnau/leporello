<?php
namespace Leporello\Tests;
use PHPUnit\Framework\TestCase;
final class SpecReviewTest extends TestCase {
use Webspace { setUp as private baseSetUp; }
use FirstAdmin, SecondFactorLogin, PanelClient;
protected function setUp(): void {
 $this->baseSetUp();
 $this->createFirstAdmin(self::EMAIL,self::PASSWORD);
 $this->anna=$this->logIn();
}
public function testABA(): void {
 $first=self::body($this->autosave(0,['title'=>'First draft']))['changeSet'];
 $this->assertSame(200,$this->api('POST','pages/'.self::KURS.'/change-set/publish',['rev'=>1])['status']);
 $new=self::body($this->autosave(0,['raum'=>'New unsaved room']))['changeSet'];
 $oldTab=$this->autosave($first['rev'],['title'=>'Old tab typing']);
 echo json_encode([$first,$new,$oldTab['status'],self::body($oldTab)]),"\n";
 $this->assertSame(409,$oldTab['status']);
}
public function testHandEditDelete(): void {
 $id=self::decode($this->leporello(['media:import', __DIR__.'/fixtures/media/foto.jpg'])[1])['media'];
 $this->leporello(['media:uses','--rebuild']);
 $file='content/backstube/page.json';
 file_put_contents("$this->site/$file",str_replace('md_01JFQB00000000000000000000',$id,$this->read($file)));
 $adopt=$this->leporello(['adopt']);
 $delete=$this->leporello(['media:delete',$id]);
 echo json_encode([$adopt,$delete,str_contains($this->read($file),$id),file_exists("$this->site/media/$id/media.json")]),"\n";
 $this->assertSame(1,$delete[0]);
}
public function testCrashRefresh(): void {
 $this->get('/');
 $this->leporello(['media:uses','--rebuild']);
 $id='cs_01JFZ000000000000000000001';
 file_put_contents("$this->site/content/.changes/pending/$id.json",json_encode(['id'=>$id,'status'=>'approved','format'=>1,'author'=>'user:ben','changes'=>[['page'=>'pg_01JFQ9K0NTAKT0000000000000','field'=>'title','before'=>'Kontakt','after'=>'Contact updated']]]));
 $kill=$this->leporello(['publish',$id],['LEPORELLO_TEST_TRACE'=>'1','LEPORELLO_TEST_CRASH_AT'=>'3']);
 echo json_encode($kill),"\n";
 $this->assertSame(9,$kill[0]);
 $this->assertFileExists("$this->site/content/.changes/log/0000/00000001.json");
 $visit=$this->get('/');
 $this->assertSame(200,$visit['status']);
 $recover=$this->leporello(['publish',$id]);
 echo json_encode([$recover,trim($this->read('cache/.seq')),self::decode($this->read('content/kontakt/page.json'))['fields']['title'],$this->read('cache/index.html')]),"\n";
 $this->assertStringContainsString('Contact updated',$this->read('cache/index.html'));
}
public function testStackRedaction(): void {
 $page=self::decode($this->read('content/backstube/page.json'));
 $old=$page['fields']['inhalt']; $next=$old;
 $next[0]['fields']['titel']='New title';
 $address="inhalt/{$next[0]['id']}/titel";
 $id='cs_01JFZ000000000000000000001';
 file_put_contents("$this->site/content/.changes/pending/$id.json",json_encode(['id'=>$id,'status'=>'approved','format'=>1,'author'=>'user:ben','changes'=>[['page'=>$page['id'],'field'=>'inhalt','before'=>$old,'after'=>$next]]]));
 $one=$this->leporello(['publish',$id]);
 echo json_encode($one),"\n"; $this->assertSame(0,$one[0]);
 $id='cs_01JFZ000000000000000000002';
 file_put_contents("$this->site/content/.changes/pending/$id.json",json_encode(['id'=>$id,'status'=>'approved','format'=>1,'author'=>'user:ben','changes'=>[['page'=>$page['id'],'field'=>$address,'before'=>'New title','after'=>'Final title']]]));
 $two=$this->leporello(['publish',$id]); $this->assertSame(0,$two[0]);
 $out=$this->leporello(['redact',$page['id'],$address,'test']);
 echo json_encode([$out,$this->logEntry(1)['changes'][0]['after'][0]['fields']['titel']]),"\n";
 $this->assertSame(0,$out[0]);
 $this->assertNull($this->logEntry(1)['changes'][0]['after'][0]['fields']['titel']);
}
public function testNumericSlug(): void {
 $save=$this->api('PUT','pages/pg_01JFQ9K0NTAKT0000000000000/change-set',['rev'=>0,'changes'=>[['field'=>'$path','after'=>'2027']]]);
 echo json_encode($save),"\n"; $this->assertSame(200,$save["status"],$this->serverLog());
 $publish=$this->api('POST','pages/pg_01JFQ9K0NTAKT0000000000000/change-set/publish',['rev'=>1]);
 echo json_encode([$publish,$this->get('/')['status'],$this->get('/2027/')['status'],file_exists("$this->site/content/2027/page.json")]),"\n",$this->serverLog();
 $this->assertSame(200,$this->get('/')['status']);
}
public function testUnseenRevert(): void {
 $id=$this->publishAsAnna(['title'=>'A']);
 $this->publishAsColleague(['title'=>['A','B']]);
 $review=$this->api('POST','pages/'.self::KURS.'/revert',['id'=>$id]);
 $this->assertSame(409,$review['status']);
 $this->publishAsColleague(['title'=>['B','C']], 'cs_01JFQC011EGE00000000000001');
 $decision=$this->api('POST','pages/'.self::KURS.'/revert',['id'=>$id,'resolutions'=>[['field'=>'title','keep'=>'mine']]]);
 echo json_encode([self::body($review)['revert']['conflicts'],$decision['status'],$this->logEntry(4)['changes'],$this->live('title')]),"\n";
 $this->assertSame(409,$decision['status']);
}
public function testHandEditRecovery(): void {
 $this->leporello(['media:uses','--rebuild']);
 $id='cs_01JFZ000000000000000000001';
 file_put_contents("$this->site/content/.changes/pending/$id.json",json_encode(['id'=>$id,'status'=>'approved','format'=>1,'author'=>'user:ben','changes'=>[['page'=>self::KURS,'field'=>'title','before'=>'Brotbackkurs','after'=>'Contact updated']]]));
 $kill=$this->leporello(['publish',$id],['LEPORELLO_TEST_TRACE'=>'1','LEPORELLO_TEST_CRASH_AT'=>'3']);
 $this->assertSame(9,$kill[0]);
 $this->assertFileExists("$this->site/content/.changes/log/0000/00000001.json");
 file_put_contents("$this->site/".self::KURS_FILE,str_replace('Brotbackkurs','Hand edited',$this->read(self::KURS_FILE)));
 $this->assertSame('Hand edited',$this->live('title'));
 $recover=$this->leporello(['adopt']);
 echo json_encode([$kill,$recover,$this->live('title'),$this->logEntry(1)['changes'],$this->logEntry(2)]),"\n";
 $this->assertSame('Hand edited',$this->live('title'));
}
public function testDatedCrash(): void {
 $this->restartServer(['LEPORELLO_TEST_NOW'=>'2027-01-01T10:00:00Z']);
 file_put_contents($this->release().'/site/layout.php', '<?= $dates->hasPassed("2027-01-02") ? "ENDED" : "ACTIVE" ?>',FILE_APPEND);
 foreach(['/','/kontakt/'] as $path) $this->assertStringContainsString('ACTIVE',$this->get($path)['body']);
 echo $this->read('cache/.boundaries'),"\n";
 $clock=['LEPORELLO_TEST_NOW'=>'2027-01-03T10:00:00Z'];
 $kill=$this->leporello(['due'],$clock+['LEPORELLO_TEST_TRACE'=>'1','LEPORELLO_TEST_CRASH_AT'=>'3']);
 $this->assertSame(9,$kill[0]);
 $again=$this->leporello(['due'],$clock);
 echo json_encode([$kill,$again,$this->read('cache/.boundaries'),$this->read('cache/.wake'),substr($this->read('cache/kontakt/index.html'),-6)]),"\n";
 $this->assertStringContainsString('ENDED',$this->read('cache/kontakt/index.html'));
}
}
