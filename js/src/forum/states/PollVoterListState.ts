import app from 'flarum/forum/app';
import PaginatedListState from 'flarum/common/states/PaginatedListState';
import { ApiResponsePlural } from 'flarum/common/Store';
import PollOption from '../models/PollOption';
import PollVote from '../models/PollVote';

export default class PollVoterListState extends PaginatedListState<PollVote> {
  public failed: boolean = false;

  constructor(option: PollOption) {
    super({ filter: { option: option.id()! } }, 1, 20);
  }

  get type(): string {
    return 'poll_votes';
  }

  // Overridden to pass an error handler: the modal shows the error itself, so
  // the request must not show an alert as well.
  protected loadPage(page: number = 1): Promise<ApiResponsePlural<PollVote>> {
    this.failed = false;

    const { include, ...params } = this.requestParams();

    return app.store
      .find<PollVote[]>(
        this.type,
        {
          ...params,
          ...(include && { include: [include].flat().join(',') }),
          page: { ...params.page, offset: this.pageSize! * (page - 1), limit: this.pageSize! },
        },
        undefined,
        { errorHandler: () => {} }
      )
      .then((results) => {
        const meta = results.payload.meta?.page;

        this.pageSize = meta?.limit || this.pageSize;
        this.totalItems = meta?.total ?? null;

        return results;
      });
  }

  // Core redraws only when a load succeeds.
  protected errorShownByRequest<T>(promise: Promise<T>): Promise<T> {
    promise.catch(() => {
      this.failed = true;
      m.redraw();
    });

    return promise;
  }
}
