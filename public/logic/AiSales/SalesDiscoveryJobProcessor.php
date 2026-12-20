<?php
namespace App\AiSales;
/** Processes discovery jobs; no DB transaction is open during external calls. */
class SalesDiscoveryJobProcessor
{
	public function __construct(private SalesDiscoveryJobRepository $jobs,private AiSalesAgentClient $client) {}
	public function process(int $limit=10): array {
		$stats=['recovered'=>$this->jobs->recoverAbandoned(),'claimed'=>0,'completed'=>0,'retried'=>0,'failed'=>0,'errors'=>[]];
		for($i=0;$i<max(0,$limit);$i++){
			$token=bin2hex(random_bytes(32)); $job=$this->jobs->claimNext($token);
			if($job===null) break; $stats['claimed']++;
			try{
				$payload=is_array($job['request_payload']??null)?$job['request_payload']:[];
				$companies=$this->client->discoverCompanies($payload);
				if($this->jobs->markCompleted((int)$job['sales_discovery_job_id'],$token,$companies)) $stats['completed']++;
			}catch(\Throwable $e){
				$updated=$this->jobs->recordFailure((int)$job['sales_discovery_job_id'],$token,'Discovery provider failed ('.(new \ReflectionClass($e))->getShortName().').',$e instanceof \InvalidArgumentException);
				if($updated!==null){$stats[$updated['status']==='FAILED'?'failed':'retried']++;}
				$stats['errors'][]=['job_id'=>(int)$job['sales_discovery_job_id'],'error'=>'Discovery job failed.'];
			}
		}
		return $stats;
	}
}
