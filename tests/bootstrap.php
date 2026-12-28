<?php
require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/public/logic/global_arrays.php';
require_once dirname(__DIR__) . '/public/inc/functions.php';
// TEMP diagnostic extension (removed before final push).
final class TempAnnotationExtension
	implements \PHPUnit\Runner\Extension\Extension
{
	public function bootstrap(
		\PHPUnit\TextUI\Configuration\Configuration $configuration,
		\PHPUnit\Runner\Extension\Facade $facade,
		\PHPUnit\Runner\Extension\ParameterCollection $parameters
	): void {
		$annotate = static function ($event): void {
			$test = $event->test();
			$name = method_exists($test, 'name')
				? $test->name() : get_class($test);
			$message = $event->throwable()->className()
				. ': ' . $event->throwable()->message();
			$text = substr(str_replace(
				["\r", "\n", '%'],
				[' ', ' ', '%25'],
				$name . ' ' . $message
			), 0, 800);
			fwrite(STDOUT, "\n::error::TEMPFAIL " . $text . "\n");
		};
		$facade->registerSubscribers(
			new class($annotate)
				implements \PHPUnit\Event\Test\FailedSubscriber {
				public function __construct(private $fn) {}
				public function notify(
					\PHPUnit\Event\Test\Failed $event
				): void { ($this->fn)($event); }
			},
			new class($annotate)
				implements \PHPUnit\Event\Test\ErroredSubscriber {
				public function __construct(private $fn) {}
				public function notify(
					\PHPUnit\Event\Test\Errored $event
				): void { ($this->fn)($event); }
			}
		);
	}
}
