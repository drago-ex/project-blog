<?php declare(strict_types=1);

namespace App\Model\Blog;

use Dibi\Connection;
use Dibi\Exception;
use Dibi\Expression;
use Drago\Database\ExtraFluent;
use Drago\Database\Table;
use function is_string;


readonly class ArticleRepository
{
	/** The authors are rows of the table users of drago-ex/project-permission. */
	private const string UsersTable = 'users',
		UserId = 'id',
		UserName = 'username',
		UserEmail = 'email';

	/** @var Table<ArticleEntity> */
	public Table $table;


	public function __construct(Connection $db)
	{
		$this->table = new Table($db, ArticleEntity::Table, ArticleEntity::PrimaryKey, ArticleEntity::class);
	}


	/** @return ExtraFluent<ArticleEntity> */
	public function getArticlesFluent(): ExtraFluent
	{
		// numbers of all and of the not yet approved comments, for the column of the administration grid
		$comments = '(SELECT COUNT(*) FROM %n c WHERE c.%n = %n.%n';
		$args = [CommentEntity::Table, CommentEntity::ColumnArticleId, ArticleEntity::Table, ArticleEntity::PrimaryKey];
		return $this->table->read(
			"*, $comments) AS comments_total, $comments AND c.%n = 0) AS comments_pending",
			...[...$args, ...$args, CommentEntity::ColumnApproved],
		)
			->orderBy(ArticleEntity::PrimaryKey, 'DESC');
	}


	/**
	 * What the front shows: a published article whose date has come (a future date waits for it).
	 * One condition for the list, the detail and the used categories, so they always agree.
	 */
	public static function publishedCondition(): Expression
	{
		return new Expression(
			'%n = ? AND %n <= ?',
			ArticleEntity::ColumnStatus,
			ArticleEntity::StatusPublished,
			ArticleEntity::ColumnPublishedAt,
			new \DateTimeImmutable,
		);
	}


	/**
	 * Published articles of the front, the newest first.
	 * @return ExtraFluent<ArticleEntity>
	 */
	public function getPublishedArticles(?int $categoryId = null): ExtraFluent
	{
		$fluent = $this->table->read('*')
			->where(self::publishedCondition())
			->orderBy(ArticleEntity::ColumnPublishedAt, 'DESC')
			->orderBy(ArticleEntity::PrimaryKey, 'DESC');

		if ($categoryId !== null) {
			$fluent->where('%n = ?', ArticleEntity::ColumnCategoryId, $categoryId);
		}

		return $fluent;
	}


	/** @throws Exception */
	public function getPublishedBySlug(string $slug): ?ArticleEntity
	{
		return $this->table->read('*')
			->where('%n = ?', ArticleEntity::ColumnSlug, $slug)
			->where(self::publishedCondition())
			->record();
	}


	/**
	 * Names and email addresses of the authors, from the table users of drago-ex/project-permission (the email is null
	 * when the sign-in of the project does not know it).
	 * @param list<int> $ids
	 * @return array<int, array{username: string, email: ?string}> by the user id
	 */
	public function getAuthors(array $ids): array
	{
		if ($ids === []) {
			return [];
		}

		$authors = [];
		$rows = $this->table->getConnection()
			->select('%n, %n, %n', self::UserId, self::UserName, self::UserEmail)
			->from(self::UsersTable)
			->where('%n IN %in', self::UserId, $ids)
			->fetchAll();

		foreach ($rows as $row) {
			$email = $row[self::UserEmail];
			$authors[(int) $row[self::UserId]] = [
				'username' => (string) $row[self::UserName],
				'email' => is_string($email) && $email !== '' ? $email : null,
			];
		}

		return $authors;
	}


	/**
	 * Publishes articles or takes them back to drafts (the menu of the state in the article grid). A published
	 * article without a date gets the current one, or the front would not show it.
	 * @param array<int> $ids
	 * @throws Exception
	 */
	public function setStatus(array $ids, string $status): void
	{
		$this->table->update([ArticleEntity::ColumnStatus => $status])
			->where('%n IN %in', ArticleEntity::PrimaryKey, $ids)
			->execute();

		if ($status === ArticleEntity::StatusPublished) {
			$this->table->update([ArticleEntity::ColumnPublishedAt => new \DateTimeImmutable])
				->where('%n IN %in AND %n IS NULL', ArticleEntity::PrimaryKey, $ids, ArticleEntity::ColumnPublishedAt)
				->execute();
		}
	}
}
