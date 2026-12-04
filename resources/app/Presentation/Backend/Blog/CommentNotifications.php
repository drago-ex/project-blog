<?php declare(strict_types=1);

namespace App\Presentation\Backend\Blog;

use App\Model\Blog\CommentRepository;
use Drago\UI\Backend\Notification\Notification;
use Drago\UI\Backend\Notification\NotificationProvider;
use Dibi\Exception;
use Nette\Security\User;


/**
 * The comments waiting for approval, in the bell of the navbar and as the number next to "Blog" in the menu; the
 * article list shows them by article. Only a user who may approve comments gets it.
 */
final readonly class CommentNotifications implements NotificationProvider
{
	public function __construct(
		private CommentRepository $commentRepository,
		private User $user,
	) {
	}


	/** @throws Exception */
	public function getNotifications(): array
	{
		if (!$this->user->isAllowed('Backend:Blog', 'approveComment')) {
			return [];
		}

		return [new Notification(
			'Comments waiting for approval',
			'Backend:Blog:default',
			$this->commentRepository->countPending(),
			item: 'blog',
		)];
	}
}
