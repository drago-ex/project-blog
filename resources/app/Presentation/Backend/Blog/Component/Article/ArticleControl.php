<?php declare(strict_types=1);

namespace App\Presentation\Backend\Blog\Component\Article;

use App\Model\Blog\ArticleEntity;
use App\Model\Blog\ArticleImages;
use App\Model\Blog\ArticleRepository;
use App\Model\Blog\CategoryEntity;
use App\Model\Blog\CategoryRepository;
use App\Model\Blog\CommentEntity;
use App\Model\Blog\CommentRepository;
use App\Presentation\Backend\Blog\Component\BaseControl;
use App\Presentation\Backend\Blog\Component\Category\CategoryControl;
use App\Presentation\Backend\Blog\Component\Factory;
use Dibi\Exception;
use Drago\Application\UI\Alert;
use Drago\Datagrid\DataGrid;
use Drago\Datagrid\Exception\InvalidColumnException;
use Drago\Datagrid\Exception\InvalidConfigurationException;
use Drago\Form\Autocomplete;
use Drago\Permission\Add;
use Drago\Permission\Edit;
use Drago\Permission\Privilege;
use Drago\Permission\View;
use Drago\Texy\TexyFormatter;
use Drago\Texy\TexyToolbar;
use Nette\Application\Attributes\Persistent;
use Nette\Application\Attributes\Requires;
use Nette\Application\BadRequestException;
use Nette\Application\ForbiddenRequestException;
use Nette\Application\UI\Form;
use Nette\Application\UI\InvalidLinkException;
use Nette\Utils\Html;


/**
 * One form adds and edits an article, as Nette recommends (best-practices/creating-editing-form): the id of the edited
 * article is persistent, so the submit knows it, and the factory attaches addSucceeded() or editSucceeded() by it.
 */
class ArticleControl extends BaseControl
{
	/** The name of the offcanvas of the comments, for its id. */
	private const string Comments = 'comments';

	/** Largest uploaded cover image (8 MB); it is made smaller by ArticleImages. */
	private const int MaxImageSize = 8 * 1024 * 1024;

	/** The article being edited, null while adding. */
	#[Persistent]
	public ?int $id = null;

	/** The article whose comments are shown in their offcanvas. */
	private ?int $commentsArticleId = null;

	/** The comment that asks for the confirmation of its delete. */
	private ?int $confirmDeleteComment = null;

	/** The article whose main image a signal redraws (its form is not sent then). */
	private ?int $imageArticleId = null;

	/** The main image asks for the confirmation of its removal. */
	private bool $confirmRemoveImage = false;


	public function __construct(
		public Factory $factory,
		private readonly ArticleRepository $articleRepository,
		private readonly ArticleImages $articleImages,
		private readonly CategoryRepository $categoryRepository,
		private readonly CommentRepository $commentRepository,
		private readonly TexyToolbar $texyToolbar,
		private readonly TexyFormatter $texyFormatter,
		private readonly CategoryControl $categoryControl,
	) {
		parent::__construct($this->factory);
	}


	/** @throws Exception */
	public function render(): void
	{
		$template = $this->createRender();
		assert($template instanceof ArticleTemplate);

		// the edited article (also when the form is shown again with errors) shows its main image
		$id = $this->imageArticleId ?? $this->id ?? 0;
		$template->mainImage = $id > 0 ? $this->articleRepository->table->get($id)->record()?->image : null;
		$template->confirmRemoveImage = $this->confirmRemoveImage;

		// a new category written before a validation error stays open
		$template->newCategory = (string) $this->getComponent('article')->getComponent(ArticleValues::NewCategory)->getValue() !== '';

		$template->articleId = $id;

		// the comments of the article chosen in the grid, in their own offcanvas
		$template->commentsId = $this->getDialogId(self::Comments);
		if ($this->commentsArticleId !== null) {
			$template->commentsTitle = $this->getItemTitle($this->commentsArticleId);
			$template->comments = $this->commentRepository->getByArticle($this->commentsArticleId)->recordAll();
			foreach ($template->comments as $comment) {
				// basic Texy like on the website, made safe by TexyFormatter
				$template->commentHtml[$comment->id] = $this->texyFormatter->toBasicHtml($comment->content);
			}
		}

		$template->confirmDeleteComment = $this->confirmDeleteComment;

		$template->setFile(__DIR__ . '/article.latte');
		$template->render();
	}


	/**
	 * Opens the comments of an article (the button of the grid); it only reads, the page is enough.
	 * @throws Exception
	 * @throws InvalidLinkException
	 */
	#[View]
	#[Requires(ajax: true)]
	public function handleComments(int $id): void
	{
		if ($this->getItemTitle($id) === null) {
			$this->error();
		}

		$this->openOffcanvas(name: self::Comments);
		$this->redrawComments($id);
	}


	/**
	 * Approves a comment of the article.
	 * @throws Exception
	 * @throws InvalidLinkException
	 */
	#[Privilege('approveComment')]
	#[Requires(methods: 'POST', ajax: true)]
	public function handleApproveComment(int $commentId): void
	{
		$comment = $this->getComment($commentId);
		$this->commentRepository->approve($commentId);
		$this->addFlashMessage('The comment has been approved.', Alert::Success);
		$this->addRedraw($this->snippetMessage);
		$this->redrawComments($comment->articleId, gridChanged: true);
	}


	/**
	 * Asks at a comment whether to delete it.
	 * @throws Exception
	 * @throws InvalidLinkException
	 */
	#[Privilege('deleteComment')]
	#[Requires(ajax: true)]
	public function handleConfirmDeleteComment(int $commentId): void
	{
		$comment = $this->getComment($commentId);
		$this->confirmDeleteComment = $commentId;
		$this->redrawComments($comment->articleId);
	}


	/**
	 * Hides the confirmation of a delete.
	 * @throws Exception
	 * @throws InvalidLinkException
	 */
	#[Privilege('deleteComment')]
	#[Requires(ajax: true)]
	public function handleCancelDeleteComment(int $commentId): void
	{
		$this->redrawComments($this->getComment($commentId)->articleId);
	}


	/**
	 * Deletes a comment of the article.
	 * @throws Exception
	 * @throws InvalidLinkException
	 */
	#[Privilege('deleteComment')]
	#[Requires(methods: 'POST', ajax: true)]
	public function handleDeleteComment(int $commentId): void
	{
		$comment = $this->getComment($commentId);
		$this->commentRepository->table
			->delete(CommentEntity::PrimaryKey, $commentId)
			->execute();

		$this->addFlashMessage('Delete successful.', Alert::Success);
		$this->addRedraw($this->snippetMessage);
		$this->redrawComments($comment->articleId, gridChanged: true);
	}


	/**
	 * Asks on the main image of the article whether to remove it.
	 * @throws Exception
	 */
	#[Edit]
	#[Requires(ajax: true)]
	public function handleConfirmRemoveImage(int $id): void
	{
		$this->confirmRemoveImage = true;
		$this->redrawMainImage($id);
	}


	/**
	 * Hides the confirmation of the removal.
	 * @throws Exception
	 */
	#[Edit]
	#[Requires(ajax: true)]
	public function handleCancelRemoveImage(int $id): void
	{
		$this->redrawMainImage($id);
	}


	/**
	 * Removes the main image of the article at once, without saving its form.
	 * @throws Exception
	 */
	#[Edit]
	#[Requires(methods: 'POST', ajax: true)]
	public function handleRemoveImage(int $id): void
	{
		$image = $this->redrawMainImage($id);
		if ($image !== null) {
			$this->articleRepository->table->update([ArticleEntity::ColumnImage => null])
				->where('%n = ?', ArticleEntity::PrimaryKey, $id)
				->execute();

			// a file that cannot be deleted is only logged, the article has no image any more
			$this->articleImages->delete($image);
		}

		$this->addFlashMessage('The main image has been removed.', Alert::Success);
		$this->addRedraw($this->snippetMessage);
	}


	/** Opens the empty form for a new article. */
	#[Add]
	#[Requires(ajax: true)]
	public function handleAdd(): void
	{
		$this->id = null;
		$this->redrawOffCanvas();
	}


	/**
	 * Opens the form with the article; the id is set before the form is created, so it gets editSucceeded().
	 * @throws Exception
	 * @throws BadRequestException
	 */
	#[Edit]
	#[Requires(ajax: true)]
	public function handleEdit(int $id): void
	{
		$item = $this->articleRepository->table->get($id)->record();
		if ($item === null) {
			$this->error();
		}

		$this->id = $id;
		$form = $this->getComponent('article');
		$form->setDefaults((array) $item);

		$sendControl = $this->getFormComponent($form, 'send');
		$sendControl?->setCaption('Edit article');

		$this->redrawOffCanvas();
	}


	/**
	 * Publishes an article or takes it back to a draft (the menu of the state in the grid); a published article
	 * without a date gets today.
	 * @throws Exception
	 * @throws InvalidLinkException
	 */
	#[Privilege('publish')]
	#[Requires(methods: 'POST', ajax: true)]
	public function handlePublish(int $id, bool $publish = true): void
	{
		$this->articleRepository->setStatus([$id], $publish ? ArticleEntity::StatusPublished : ArticleEntity::StatusDraft);
		$this->addFlashMessage(
			$publish ? 'The article has been published.' : 'The article has been taken back to a draft.',
			Alert::Success,
		);
		$this->addRedraw($this->snippetMessage);
		$this['dataGrid']->redrawDataGrid();
	}


	/** Returns the HTML of the content for the preview of the Texy toolbar; it only reads, the page is enough. */
	#[View]
	#[Requires(methods: 'POST', ajax: true)]
	public function handlePreview(): void
	{
		$this->getPresenter()->sendJson($this->texyToolbar->getPreview());
	}


	/**
	 * @throws InvalidColumnException
	 * @throws InvalidConfigurationException
	 */
	protected function createComponentDataGrid(): DataGrid
	{
		$grid = new DataGrid;
		$grid->setTranslator($this->translator);
		$grid->setFilterMode('inline');
		$grid->setDataSource($this->articleRepository->getArticlesFluent())
			->setPrimaryKey(ArticleEntity::PrimaryKey);

		$grid->addColumnText(ArticleEntity::ColumnTitle, 'Title')
			->setNaturalSort()
			->setFilterText();

		$categories = $this->categoryRepository->getNames();
		$grid->addColumnText(
			ArticleEntity::ColumnCategoryId,
			'Category',
			sortable: false,
			formatter: fn(mixed $value): string => $categories[(int) $value] ?? '',
		)
			->setFilterSelect($categories, translate: false);

		// the number of comments is a button that opens them; the ones waiting for approval stand next to it
		$grid->addColumnText(
			'comments_total',
			'Comments',
			formatter: fn(mixed $value, array $row): Html => $this->formatComments(
				(int) $row[ArticleEntity::PrimaryKey],
				(int) $value,
				(int) $row['comments_pending'],
			),
		);

		$grid->addColumnDate(ArticleEntity::ColumnPublishedAt, 'Published at', format: 'j. n. Y H:i')
			->setFilterDate(range: true);

		// the status is a badge that opens a menu of the states; without the privilege it is only read
		$grid->addColumnText(ArticleEntity::ColumnStatus, 'Status')
			->setState(
				'publish',
				fn(int $id, int|string $status) => $this->handlePublish($id, $status === ArticleEntity::StatusPublished),
				[
					ArticleEntity::StatusPublished => ['Published', 'success'],
					ArticleEntity::StatusDraft => ['Draft', 'secondary'],
				],
				enabled: $this->isAllowed('publish'),
			)
			->setFilterSelect([
				ArticleEntity::StatusDraft => 'Draft',
				ArticleEntity::StatusPublished => 'Published',
			]);

		// A row has a menu of three dots with Edit and Delete of that row; the bar under the table works with the rows
		// chosen by their checkboxes or by a click anywhere on a row.
		$grid->addActionEdit(fn(int $id) => $this->handleEdit($id))
			->setVisible($this->isAllowed('edit'));
		$grid->addActionDelete(fn(int $id) => $this->handleDelete([$id]))
			->setVisible($this->isAllowed('delete'));
		$grid->setRowClickAction('select');
		$grid->addBulkActionExport()
			->setVisible($this->isAllowed('export'));
		$grid->addBulkActionDelete(fn(array $ids) => $this->handleDelete($ids))
			->setVisible($this->isAllowed('delete'));

		// "Export" under the table: all rows of the current filters
		$grid->setExport('articles.csv', button: $this->isAllowed('export'));

		return $grid;
	}


	/** The categories in their offcanvas; the grid shows their names, so it is redrawn after a change. */
	protected function createComponentCategories(): CategoryControl
	{
		$control = $this->categoryControl;
		$control->translator = $this->translator;
		$control->onChange[] = fn() => $this->getComponent('dataGrid')->redrawDataGrid();
		return $control;
	}


	/**
	 * The form of an article; its submit needs only the page, addSucceeded() and editSucceeded() check their privilege.
	 * @throws InvalidLinkException
	 */
	#[View]
	protected function createComponentArticle(): Form
	{
		$form = $this->factory->create();
		$form->addTextInput(ArticleValues::Title, 'Title')
			->setAutocomplete(Autocomplete::Off)
			->setRequired('Please enter title.')
			->addRule($form::MaxLength, 'The title can have at most %d characters.', ArticleEntity::ColumnTitleSize);

		$form->addSlugInput(ArticleValues::Slug, 'Slug')
			->setRequired('Please enter slug.');

		// Category names are data, not texts: wrapped in Html they are not translated, the caption and prompt still are.
		$categories = array_map(fn(string $name): Html => Html::el()->setText($name), $this->categoryRepository->getNames());
		$form->addSelect(ArticleValues::CategoryId, 'Category', $categories)
			->setPrompt('No category');

		// a category is created right from the article; filled in, it is used instead of the select
		$form->addTextInput(ArticleValues::NewCategory, 'Name of the new category')
			->setAutocomplete(Autocomplete::Off)
			->setHtmlAttribute('placeholder', 'Name of the new category')
			->setNullable()
			->addRule($form::MaxLength, 'The category name can have at most %d characters.', CategoryEntity::ColumnNameSize);

		$form->addTextAreaInput(ArticleValues::Perex, 'Perex')
			->setNullable();

		$form->addUpload(ArticleValues::Upload, 'Upload a main image')
			->addRule($form::Image, 'The image must be JPEG, PNG, GIF or WebP.')
			->addRule($form::MaxFileSize, 'The image can have at most 8 MB.', self::MaxImageSize)
			->addRule(
				ArticleImages::validatePixels(...),
				'The image can have at most %d megapixels.',
				ArticleImages::MaxPixels / 1_000_000,
			);

		$form->addTextAreaInput(ArticleValues::Content, 'Content (Texy)')
			->setHtmlAttribute('data-texy-toolbar', $this->texyToolbar->getOptions($this->link('preview!')))
			->setNullable();

		$form->addSelect(ArticleValues::Status, 'Status', [
			ArticleEntity::StatusDraft => 'Draft',
			ArticleEntity::StatusPublished => 'Published',
		])
			->setDefaultValue(ArticleEntity::StatusDraft)
			->setRequired('Please select status.')
			// without the privilege publish the status is only shown; addSucceeded() and editSucceeded() keep it
			->setDisabled(!$this->isAllowed('publish'));

		$form->addDateTime(ArticleValues::PublishedAt, 'Published at');

		$form->addCheckbox(ArticleValues::CommentsEnabled, 'Allow comments')
			->setDefaultValue(true);

		$form->addSubmit('send', 'Send');
		$form->onSuccess[] = $this->id === null ? $this->addSucceeded(...) : $this->editSucceeded(...);
		// errors found on the server (e.g. a reserved slug) are shown in the open offcanvas
		$form->onError[] = fn() => $this->redrawOffCanvas();
		return $form;
	}


	/** @throws Exception */
	protected function deleteItem(int $id): void
	{
		$image = $this->articleRepository->table->get($id)->record()?->image;
		$this->articleRepository->table
			->delete(ArticleEntity::PrimaryKey, $id)
			->execute();

		$this->articleImages->delete($image);
	}


	/** @throws Exception */
	protected function getItemTitle(int $id): ?string
	{
		return $this->articleRepository->table
			->get($id)
			->record()
			?->title;
	}


	/** @throws Exception */
	private function getComment(int $id): CommentEntity
	{
		$comment = $this->commentRepository->table->get($id)->record();
		if ($comment === null) {
			$this->error();
		}

		return $comment;
	}


	/**
	 * Redraws the offcanvas of the comments. The grid shows the numbers of comments, so it is redrawn after
	 * a change.
	 * @throws InvalidLinkException
	 */
	private function redrawComments(int $articleId, bool $gridChanged = false): void
	{
		$this->commentsArticleId = $articleId;
		$this->redrawControl('comments');
		$this->redrawControl('commentsTitle');
		if ($gridChanged) {
			$this['dataGrid']->redrawDataGrid();
		}
	}


	/**
	 * Redraws only the main image of the article, so unsaved changes of its form stay; returns the image.
	 * @throws Exception
	 */
	private function redrawMainImage(int $id): ?string
	{
		$article = $this->articleRepository->table->get($id)->record();
		if ($article === null) {
			$this->error();
		}

		$this->imageArticleId = $id;
		$this->redrawControl('mainImage');
		return $article->image;
	}


	/**
	 * The cell of the comments in the grid: a button with their number that opens them in the offcanvas (gray
	 * without comments) and, next to it, the number of the ones waiting for approval.
	 * @throws InvalidLinkException
	 */
	private function formatComments(int $id, int $total, int $pending): Html
	{
		$cell = Html::el('div', ['class' => 'd-flex align-items-center gap-2 text-nowrap'])->addHtml(
			Html::el('a', [
				'href' => $this->link('comments!', ['id' => $id]),
				// a badge like the state in its row (a button would be 2px higher and stretch the row); flex keeps the icon
				// and the number on one line in the middle
				'class' => 'ajax badge badge-subtle d-inline-flex align-items-center gap-1 '
					. ($total > 0 ? 'theme-primary' : 'theme-secondary'),
				'data-naja-history' => 'off',
				'data-tooltip' => true,
				'aria-label' => $this->translate('Show the comments'),
			])
				->addHtml(Html::el('i', ['class' => 'bi bi-chat', 'aria-hidden' => 'true']))
				->addText((string) $total),
		);

		if ($pending > 0) {
			$cell->addHtml(
				Html::el('span', ['class' => 'badge badge-subtle theme-warning'])->setText($this->translate('%d pending', $pending)),
			);
		}

		return $cell;
	}


	/**
	 * Inserts a new article of the signed-in user; without the privilege publish it is a draft.
	 * @throws ForbiddenRequestException
	 * @throws InvalidLinkException
	 */
	private function addSucceeded(Form $form, ArticleValues $values): void
	{
		$this->requireAllowed('add');
		if (!$this->isAllowed('publish')) {
			$values->status = ArticleEntity::StatusDraft;
		}

		$userId = $this->getPresenter()->getUser()->getId();
		$values->authorId = is_numeric($userId) ? (int) $userId : null;
		$this->saveArticle($form, $values, null, 'Insert successful.');
	}


	/**
	 * Updates the article of the persistent id, which must exist (a URL can be forged); without the privilege publish
	 * it keeps its status.
	 * @throws Exception
	 * @throws BadRequestException
	 * @throws InvalidLinkException
	 */
	private function editSucceeded(Form $form, ArticleValues $values): void
	{
		$this->requireAllowed('edit');
		$article = $this->articleRepository->table->get((int) $this->id)->record();
		if ($article === null) {
			$this->error();
		}

		if (!$this->isAllowed('publish')) {
			$values->status = $article->status;
		}

		$values->id = $article->id;
		$this->saveArticle($form, $values, $article->image, 'Update successful.');
	}


	/**
	 * Saves the article with its new category and main image, then closes the form and leaves the edit (the id),
	 * so the next links add again.
	 * @throws InvalidLinkException
	 */
	private function saveArticle(Form $form, ArticleValues $values, ?string $oldImage, string $message): void
	{
		// the upload and the new category are not columns, they decide the columns image and category_id
		$upload = $values->upload;
		$newCategory = trim((string) $values->newCategory);
		unset($values->upload, $values->newCategory);
		$newImage = null;

		// the list is ordered by the publication date, so a published article always has one
		if ($values->status === ArticleEntity::StatusPublished && $values->publishedAt === null) {
			$values->publishedAt = new \DateTimeImmutable;
		}

		// a new category is saved together with the article, so a failed save leaves no category behind
		try {
			$this->articleRepository->table->transaction(function () use ($values, $newCategory, $upload, &$newImage): void {
				if ($newCategory !== '') {
					$values->categoryId = $this->categoryRepository->getOrCreate($newCategory);
				}

				if ($upload?->isOk()) {
					$values->image = $newImage = $this->articleImages->save($upload);
				}

				$this->articleRepository->table->save($values);
			});

		} catch (\Throwable $e) {
			// the article was not saved, so a new image would stay unused (errors show in the offcanvas by onError)
			$this->articleImages->delete($newImage);
			$form->addError(match ($e->getCode()) {
				1062 => 'This article already exists.',
				default => $this->logUnexpected($e),
			});
			return;
		}

		// the article is saved: the replaced image goes away (a file that cannot be deleted is only logged)
		if ($oldImage !== null && $newImage !== null) {
			$this->articleImages->delete($oldImage);
		}

		$this->addFlashMessage($message, Alert::Success);
		$this->addRedraw($this->snippetMessage);

		$this->id = null;
		$form->reset();
		$this->closeDialogs();
		$this['dataGrid']->redrawDataGrid();
	}
}
