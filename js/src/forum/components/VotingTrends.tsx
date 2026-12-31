import type Mithril from 'mithril';
import app from 'flarum/forum/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Placeholder from 'flarum/common/components/Placeholder';
import classList from 'flarum/common/utils/classList';
import extractText from 'flarum/common/utils/extractText';
import formatNumber from 'flarum/common/utils/formatNumber';
import Poll from '../models/Poll';
import groupVotes, { VotesInHour, VotesPoint, VotesUnit } from '../utils/groupVotes';

export interface IVotingTrendsAttrs extends ComponentAttrs {
  poll: Poll;
}

export default class VotingTrends<CustomAttrs extends IVotingTrendsAttrs = IVotingTrendsAttrs> extends Component<CustomAttrs> {
  protected hours: VotesInHour[] | null = null;
  protected failed: boolean = false;
  protected unit: VotesUnit = 'day';
  protected activeIndex: number | null = null;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void {
    super.oninit(vnode);

    this.load();
  }

  load(): Promise<void> {
    this.failed = false;

    return app
      .request<{ data: VotesInHour[] }>({
        method: 'GET',
        url: `${app.forum.attribute('apiUrl')}/polls/${this.attrs.poll.id()}/voting-trends`,
        // The error is shown in place of the graph, so no alert is needed.
        errorHandler: () => {},
      })
      .then((response) => {
        this.hours = response.data;
      })
      .catch(() => {
        this.failed = true;
      })
      .finally(() => m.redraw());
  }

  view(): Mithril.Children {
    return <div className="VotingTrends">{this.content()}</div>;
  }

  protected content(): Mithril.Children {
    if (this.failed) return this.loadError();
    if (!this.hours) return <LoadingIndicator />;
    if (!this.hours.length) return <Placeholder text={app.translator.trans('fof-polls.forum.modal.no_voters')} />;

    return (
      <>
        {this.summary()}
        {this.unitButtons()}
        {this.chart(this.points(this.unit))}
      </>
    );
  }

  protected loadError(): Mithril.Children {
    return (
      <div className="VotesModal-error" role="alert">
        <p>{app.translator.trans('fof-polls.forum.voting_trends.load_error')}</p>
        <Button className="Button" onclick={() => this.load()}>
          {app.translator.trans('fof-polls.forum.votes_modal.retry_button')}
        </Button>
      </div>
    );
  }

  protected points(unit: VotesUnit): VotesPoint[] {
    return groupVotes(this.hours!, unit, this.attrs.poll.hasEnded() ? undefined : new Date());
  }

  protected summary(): Mithril.Children {
    const days = this.points('day');
    const total = days.reduce((sum, day) => sum + day.votes, 0);
    const strongest = days.reduce((best, day) => (day.votes > best.votes ? day : best));

    return (
      <dl className="VotingTrends-summary">
        <div>
          <dt>{app.translator.trans('fof-polls.forum.voting_trends.total_label')}</dt>
          <dd>{formatNumber(total)}</dd>
        </div>
        <div>
          <dt>{app.translator.trans('fof-polls.forum.voting_trends.strongest_day_label')}</dt>
          <dd>
            {strongest.start.format('ll')} <small>{this.voteCount(strongest)}</small>
          </dd>
        </div>
      </dl>
    );
  }

  protected unitButtons(): Mithril.Children {
    return (
      <div className="ButtonGroup VotingTrends-units" role="group">
        {this.unitButton('day', app.translator.trans('fof-polls.forum.voting_trends.day_button'))}
        {this.unitButton('week', app.translator.trans('fof-polls.forum.voting_trends.week_button'))}
      </div>
    );
  }

  protected unitButton(unit: VotesUnit, label: Mithril.Children): Mithril.Children {
    const active = this.unit === unit;

    return (
      <Button className={classList('Button', { active })} aria-pressed={String(active)} onclick={() => this.showUnit(unit)}>
        {label}
      </Button>
    );
  }

  protected showUnit(unit: VotesUnit): void {
    this.unit = unit;
    this.activeIndex = null;
  }

  protected chart(points: VotesPoint[]): Mithril.Children {
    const ticks = this.ticks(Math.max(...points.map((point) => point.votes)));

    return (
      <div className="VotingTrends-chart">
        <div className="VotingTrends-readout">{this.readout(points)}</div>
        <div className="VotingTrends-votes" aria-hidden="true">
          {ticks.map((tick) => (
            <span>{formatNumber(tick)}</span>
          ))}
        </div>
        <div
          className="VotingTrends-plot"
          onpointerdown={(e: PointerEvent) => this.pointAt(e, points)}
          onpointermove={(e: PointerEvent) => this.pointAt(e, points)}
          onpointerleave={this.onpointerleave.bind(this)}
        >
          {this.graph(points, ticks)}
          {this.marker(points, ticks[0])}
          {this.slider(points)}
        </div>
        <div className="VotingTrends-dates" aria-hidden="true">
          {this.dates(points)}
        </div>
      </div>
    );
  }

  /**
   * Whole numbers from the top of the graph down to 0.
   */
  protected ticks(max: number): number[] {
    const rough = Math.max(1, max / 3);
    const magnitude = 10 ** Math.floor(Math.log10(rough));
    const step = [1, 2, 5, 10].map((factor) => factor * magnitude).find((value) => value >= rough)!;
    const count = Math.ceil(max / step);

    return Array.from({ length: count + 1 }, (_, i) => (count - i) * step);
  }

  /**
   * Distance from the left edge, in percent.
   */
  protected x(index: number, points: VotesPoint[]): number {
    return points.length === 1 ? 50 : (index / (points.length - 1)) * 100;
  }

  protected graph(points: VotesPoint[], ticks: number[]): Mithril.Children {
    return (
      <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
        {ticks.map((tick) => {
          const y = 100 - (tick / ticks[0]) * 100;

          return <line className="VotingTrends-grid" x1="0" x2="100" y1={y} y2={y} />;
        })}
        {this.line(points, ticks[0])}
      </svg>
    );
  }

  protected line(points: VotesPoint[], top: number): Mithril.Children {
    if (points.length === 1) return null;

    const line = points.map((point, i) => `${this.x(i, points)},${100 - (point.votes / top) * 100}`).join(' ');

    return (
      <>
        <polygon className="VotingTrends-area" points={`0,100 ${line} 100,100`} />
        <polyline className="VotingTrends-line" points={line} />
      </>
    );
  }

  protected marker(points: VotesPoint[], top: number): Mithril.Children {
    // A single point has no line, so it is always marked.
    const index = points.length === 1 ? 0 : this.activeIndex;

    if (index === null) return null;

    return (
      <div className="VotingTrends-marker" style={{ left: `${this.x(index, points)}%` }}>
        <span style={{ bottom: `${(points[index].votes / top) * 100}%` }} />
      </div>
    );
  }

  protected readout(points: VotesPoint[]): Mithril.Children {
    if (this.activeIndex === null) return null;

    const point = points[this.activeIndex];

    return (
      <div style={this.labelPosition(this.activeIndex, points)}>
        <strong>{this.voteCount(point)}</strong> {this.date(point)}
      </div>
    );
  }

  /**
   * One tab stop for the whole graph: the arrow keys go from point to point,
   * and a screen reader reads each one.
   */
  protected slider(points: VotesPoint[]): Mithril.Children {
    const last = points.length - 1;
    const index = this.activeIndex ?? last;

    return (
      <input
        type="range"
        min="0"
        max={last}
        value={index}
        aria-label={extractText(app.translator.trans('fof-polls.forum.voting_trends.graph_label'))}
        aria-valuetext={`${this.date(points[index])}, ${extractText(this.voteCount(points[index]))}`}
        onfocus={() => (this.activeIndex = index)}
        oninput={(e: InputEvent) => (this.activeIndex = Number((e.target as HTMLInputElement).value))}
        onblur={() => (this.activeIndex = null)}
      />
    );
  }

  protected dates(points: VotesPoint[]): Mithril.Children {
    const last = points.length - 1;

    return [...new Set([0, Math.round(last / 2), last])].map((index) => (
      <span style={this.labelPosition(index, points)}>{points[index].start.format('ll')}</span>
    ));
  }

  /**
   * Keeps a label at the edge inside the graph.
   */
  protected labelPosition(index: number, points: VotesPoint[]): Partial<CSSStyleDeclaration> {
    const x = this.x(index, points);

    return { left: `${x}%`, transform: `translateX(-${x}%)` };
  }

  protected date(point: VotesPoint): string {
    if (this.unit === 'day') return point.start.format('ll');

    return `${point.start.format('ll')} – ${point.start.endOf('week').format('ll')}`;
  }

  protected voteCount(point: VotesPoint): Mithril.Children {
    return app.translator.trans('fof-polls.forum.tooltip.votes', { count: point.votes });
  }

  protected pointAt(e: PointerEvent & { redraw?: boolean }, points: VotesPoint[]): void {
    const { left, width } = (e.currentTarget as HTMLElement).getBoundingClientRect();
    const share = Math.min(1, Math.max(0, (e.clientX - left) / width));
    const index = Math.round(share * (points.length - 1));

    if (index === this.activeIndex) {
      e.redraw = false;
      return;
    }

    this.activeIndex = index;
  }

  protected onpointerleave(e: PointerEvent): void {
    // A finger leaves when it lifts, and the reader still wants the value.
    if (e.pointerType === 'mouse') this.activeIndex = null;
  }
}
