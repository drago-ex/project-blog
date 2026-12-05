<?php declare(strict_types=1);

namespace App\Presentation\Backend\Blog;

use App\Model\Blog\CommentRepository;
use DateMalformedStringException;
use DateTimeImmutable;
use Dibi\Exception;
use Drago\UI\Backend\Dashboard\Chart;
use Drago\UI\Backend\Dashboard\DashboardProvider;
use Drago\UI\Backend\Dashboard\Ranking;
use Drago\UI\Backend\Dashboard\RankingItem;
use Drago\UI\Backend\Dashboard\Series;


/**
 * The blog on the dashboard: the comments of the last 30 days as a chart and the most commented articles as a ranking.
 * Titles are translation keys, article titles are data.
 */
final readonly class BlogDashboard implements DashboardProvider
{
	public function __construct(
		private CommentRepository $commentRepository,
	) {
	}


	/**
	 * @throws Exception
	 * @throws DateMalformedStringException
	 */
	public function getWidgets(): array
	{
		$days = $this->commentRepository->countByDay(30);
		$labels = array_map(fn(string $day): string => (new DateTimeImmutable($day))->format('j. n.'), array_keys($days));

		// a number of each day: columns, not a smooth line between the days
		$chart = new Chart(
			'Comments in the last 30 days',
			'Backend:Blog:default',
			'bar',
			$labels,
			[new Series('Comments', array_values($days))],
			wide: true,
			order: 10,
		);

		$ranking = new Ranking(
			'Most commented articles',
			'Backend:Blog:default',
			array_map(
				fn(array $row): RankingItem => new RankingItem($row['title'], $row['count']),
				$this->commentRepository->getMostCommented(5),
			),
			empty: 'No comments yet.',
			order: 20,
		);

		return [$chart, $ranking];
	}
}
