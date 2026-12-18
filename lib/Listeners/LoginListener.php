<?php

namespace OCA\ChurchToolsIntegration\Listeners;

use OCA\ChurchToolsIntegration\Jobs\UpdatePerson;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\PostLoginEvent;

/**
 * @template-implements IEventListener<PostLoginEvent>
 * @psalm-suppress UnusedClass
 */
final class LoginListener implements IEventListener {
	#[\Override]
	public function handle(Event $event): void {
		UpdatePerson::dispatch($event->getUser());
	}
}
