<?php declare(strict_types=1);

namespace App\Presentation\Backend\Blog;

use Drago\UI\Backend\Menu\MenuItem;
use Drago\UI\Backend\Menu\MenuProvider;


/** The item of the blog in the administration menu of drago-ex/drago-ui; the categories open from the articles. */
final class BlogMenu implements MenuProvider
{
	public function getItems(): array
	{
		return [new MenuItem('blog', 'Blog', 'Backend:Blog:default', 'bi-journal-text', section: 'content', order: 60)];
	}
}
