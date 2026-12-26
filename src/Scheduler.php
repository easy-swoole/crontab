<?php


namespace EasySwoole\Crontab;


use Cron\CronExpression;
use EasySwoole\Process\AbstractProcess;
use EasySwoole\Crontab\Protocol\Command;
use Swoole\Table;
use Swoole\Timer;

class Scheduler extends AbstractProcess
{
    private Table $schedulerTable;
    private array $sockFileMap;

    private array $timerIds = [];

    protected function run(mixed $arg): void
    {
        $this->sockFileMap = $arg['sockFileMap'];
        $this->schedulerTable = $arg['schedulerTable'];
        $jobs = $arg['jobs'];
        // The table belongs to the server and survives scheduler process restarts.
        $removedJobs = [];
        foreach ($this->schedulerTable as $jobName => $task) {
            if (!isset($jobs[$jobName])) {
                $removedJobs[] = $jobName;
            }
        }
        foreach ($removedJobs as $jobName) {
            $this->schedulerTable->del($jobName);
        }

        /** @var JobInterface $job */
        foreach ($jobs as $jobName => $job) {
            $task = $this->schedulerTable->get($jobName);
            if ($task !== false && $task['taskName'] === (string) $jobName) {
                continue;
            }

            $taskRule = ($task['taskRule'] ?? '') ?: $job->crontabRule();
            $isStop = $task['isStop'] ?? 0;
            $nextTime = $isStop === 1 ? 0 : (new CronExpression($taskRule))->getNextRunDate()->getTimestamp();
            $this->schedulerTable->set($jobName, [
                'taskName'=>$jobName,
                'taskRule' => $taskRule,
                'taskRunTimes' => 0,
                'taskNextRunTime' => $nextTime,
                'taskLastRunTime' => 0,
                'lastError' => '',
                'lastErrorTime' => 0,
                'isStop' => $isStop
            ]);
        }
        $this->cronProcess();
        //60无法被7整除。
        $timerId = Timer::tick(7 * 1000, function () {
            $this->cronProcess();
        });
        if ($timerId === false) {
            throw new \RuntimeException('Failed to create the crontab scan timer.');
        }
    }

    private function cronProcess(): void
    {
        foreach ($this->schedulerTable as $jobName => $task) {
            if (intval($task['isStop']) == 1) {
                if ($task['taskNextRunTime'] !== 0) {
                    $this->schedulerTable->set($jobName, ['taskNextRunTime' => 0]);
                }
                // 删除已添加的定时器
                if(isset($this->timerIds[$jobName])){
                    $timerId = $this->timerIds[$jobName];
                    Timer::clear($timerId);
                    unset($this->timerIds[$jobName]);
                }
                continue;
            }
            //如果重置过规则
            if($task['needRestJobTimer'] == 1){
                // 删除已添加的定时器
                if(isset($this->timerIds[$jobName])){
                    $timerId = $this->timerIds[$jobName];
                    Timer::clear($timerId);
                    unset($this->timerIds[$jobName]);
                }
                $this->schedulerTable->set($jobName, ['needRestJobTimer' => 0]);
            }

            $nextRunTime = (new CronExpression($task['taskRule']))->getNextRunDate()->getTimestamp();
            if ($task['taskNextRunTime'] != $nextRunTime) {
                $this->schedulerTable->set($jobName, ['taskNextRunTime' => $nextRunTime]);
            }

            //本轮已经创建过任务
            if (isset($this->timerIds[$jobName])) {
                continue;
            }

            $distanceTime = $nextRunTime - time();

            //太久的任务先不设定定时器
            if($distanceTime > 360){
                continue;
            }

            $timerId = Timer::after($distanceTime * 1000, function () use ($jobName) {
                $taskInfo = $this->schedulerTable->get($jobName);
                unset($this->timerIds[$jobName]);
                /** 任务拦截检测 */
                if (intval($taskInfo['isStop']) == 1) {
                    return;
                }
                if (intval($taskInfo['needRestJobTimer']) == 1) {
                    return;
                }

                if(isset($this->sockFileMap[$jobName])){
                    $sockFile = $this->sockFileMap[$jobName];
                }else{
                    $sockFile = $this->sockFileMap['normal'];
                }
                $request = new Command();
                $request->setCommand(Command::COMMAND_EXEC_JOB);
                $request->setArg($jobName);
                Crontab::sendToWorker($request,$sockFile);
            });
            if ($timerId) {
                $this->timerIds[$jobName] = $timerId;
            }
        }
    }

    protected function onShutDown(): void
    {
        parent::onShutDown();
        Timer::clearAll();
    }
}
