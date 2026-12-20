// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import UserJson from 'interfaces/user-json';
import { route } from 'laroute';
import { computed, makeObservable } from 'mobx';
import { observer } from 'mobx-react';
import * as React from 'react';
import { classWithModifiers } from 'utils/css';
import { formatNumber, formatStarRating } from 'utils/html';
import { trans, transChoice } from 'utils/lang';
import Controller from './controller';

interface Props {
  controller: Controller;
  favourites?: UserJson[];
  part: 'numbers' | 'ratings';
}

export function getRatingSummary(ratingsRaw: number[]) {
  // ratingsRaw[0] is invalid rating 0 data
  const ratings = ratingsRaw.slice(1);
  let negative = 0;
  let positive = 0;

  ratings.forEach((count, i) => {
    if (i < 5) {
      negative += count;
    } else {
      positive += count;
    }
  });

  return {
    negative,
    positive,
    ratings,
    total: negative + positive,
  };
}

@observer
export default class Stats extends React.Component<Props> {
  @computed
  private get ratingSummary() {
    return getRatingSummary(this.props.controller.beatmapset.ratings);
  }

  private get statKeys() {
    switch (this.props.controller.currentBeatmap.mode) {
      case 'mania':
        return ['cs', 'drain', 'accuracy', 'difficulty_rating'] as const;
      case 'taiko':
        return ['drain', 'accuracy', 'difficulty_rating'] as const;
      default:
        return ['cs', 'drain', 'accuracy', 'ar', 'difficulty_rating'] as const;
    }
  }

  constructor(props: Props) {
    super(props);
    makeObservable(this);
  }

  render() {
    if (this.props.part === 'ratings') {
      return this.renderRatingsSection();
    }

    const beatmap = this.props.controller.currentBeatmap;
    const showSpinners = beatmap.mode !== 'mania' && beatmap.count_spinners > 0;

    return (
      <section className='beatmapset-header-v2__section beatmapset-header-v2__stats'>
        <h2 className='beatmapset-header-v2__section-title'>Difficulty Statistics</h2>

        <div className={classWithModifiers('beatmapset-header-v2__counts', { two: !showSpinners })}>
          {this.renderCount('Circles', beatmap.count_circles, trans('beatmapsets.show.stats.count_circles'))}
          {this.renderCount('Sliders', beatmap.count_sliders, trans('beatmapsets.show.stats.count_sliders'))}
          {showSpinners && this.renderCount('Spinners', beatmap.count_spinners, 'Spinner Count')}
        </div>

        <div className='beatmapset-header-v2__stat-rows'>
          {this.statKeys.map(this.renderStat)}
        </div>
      </section>
    );
  }

  private renderBar(value: number, modifier?: string) {
    return (
      <div className={`beatmapset-header-v2__bar ${modifier == null ? '' : `beatmapset-header-v2__bar--${modifier}`}`}>
        <div className='beatmapset-header-v2__bar-fill' style={{ width: `${Math.max(0, Math.min(1, value)) * 100}%` }} />
      </div>
    );
  }

  private renderCount(label: string, count: number, title?: string) {
    return (
      <div className='beatmapset-header-v2__count' title={title}>
        <div className='beatmapset-header-v2__count-label'>{label}</div>
        <div className='beatmapset-header-v2__count-value'>{formatNumber(count)}</div>
      </div>
    );
  }

  private renderFavourites() {
    const beatmapset = this.props.controller.beatmapset;
    const count = beatmapset.favourite_count;
    if (count <= 0) {
      return null;
    }

    const shown = this.props.favourites ?? [];

    return (
      <div className='beatmapset-header-v2__rating-block'>
        <div className='beatmapset-header-v2__rating-header'>
          <span className='beatmapset-header-v2__rating-label'>{trans('beatmapsets.show.stats.favourites')}</span>
          <span className='beatmapset-header-v2__rating-meta'>{formatNumber(count)}</span>
        </div>
        {shown.length > 0 && (
          <div className='beatmapset-header-v2__favourites'>
            {shown.map((user) => (
              <a
                key={user.id}
                className='beatmapset-header-v2__favourite js-usercard'
                data-card-size='compact'
                data-tooltip-position='top center'
                data-user-id={user.id}
                href={route('users.show', { user: user.id })}
                style={{ backgroundImage: `url('${user.avatar_url}')` }}
              />
            ))}
            {count > shown.length && (
              <span className='beatmapset-header-v2__favourites-more'>+{formatNumber(count - shown.length)}</span>
            )}
          </div>
        )}
      </div>
    );
  }

  private renderPlayCounts() {
    const beatmapset = this.props.controller.beatmapset;
    const beatmap = this.props.controller.currentBeatmap;
    const showTotal = beatmapset.play_count > 0;
    const showDiff = beatmap.playcount > 0 && beatmapset.beatmaps.length > 1;

    if (!showTotal && !showDiff) {
      return null;
    }

    return (
      <div className={classWithModifiers('beatmapset-header-v2__counts', { single: !(showTotal && showDiff), two: showTotal && showDiff })}>
        {showTotal && this.renderCount('Total Plays', beatmapset.play_count)}
        {showDiff && this.renderCount('Difficulty Plays', beatmap.playcount)}
      </div>
    );
  }

  private renderRating() {
    if (!this.props.controller.beatmapset.is_scoreable) {
      return null;
    }

    const { negative, positive, ratings, total } = this.ratingSummary;
    if (total === 0) {
      return null;
    }

    const maxValue = Math.max(1, ...ratings);

    return (
      <>
        <div className='beatmapset-header-v2__rating-block'>
          <div className='beatmapset-header-v2__rating-header'>
            <span className='beatmapset-header-v2__rating-label'>{trans('beatmapsets.show.stats.user-rating')}</span>
            <span className='beatmapset-header-v2__rating-meta'>{formatNumber(this.props.controller.beatmapset.rating, 2)} / 10</span>
          </div>
          <div className='beatmapset-header-v2__rating-values'>
            <span className='beatmapset-header-v2__rating-pos' title='Positive ratings (6–10)'>{formatNumber(positive)} positive</span>
            <span className='beatmapset-header-v2__rating-neg' title='Negative ratings (1–5)'>{formatNumber(negative)} negative</span>
          </div>
          {this.renderBar(positive / total, 'rating')}
        </div>

        <div className='beatmapset-header-v2__rating-block'>
          <div className='beatmapset-header-v2__rating-label'>{trans('beatmapsets.show.stats.rating-spread')}</div>
          <div className='beatmapset-header-v2__spread'>
            {ratings.map((count, i) => (
              <div
                key={i}
                className={`beatmapset-header-v2__spread-bar beatmapset-header-v2__spread-bar--${i + 1}`}
                style={{ height: `${count === 0 ? 4 : Math.max(8, 100 * count / maxValue)}%`, opacity: count === 0 ? 0.25 : 1 }}
                title={`${i + 1}: ${formatNumber(count)}`}
              />
            ))}
          </div>
        </div>
      </>
    );
  }

  private renderRatingsSection() {
    const playCounts = this.renderPlayCounts();
    const successRate = this.renderSuccessRate();
    const ratings = this.renderRating();
    const favourites = this.renderFavourites();

    if (playCounts == null && successRate == null && ratings == null && favourites == null) {
      return null;
    }

    const title = ratings != null ? 'Ratings & Activity' : 'Activity';

    return (
      <section className='beatmapset-header-v2__section beatmapset-header-v2__ratings'>
        <h2 className='beatmapset-header-v2__section-title'>{title}</h2>
        {playCounts}
        {successRate}
        {ratings}
        {favourites}
      </section>
    );
  }

  private readonly renderStat = (key: typeof this.statKeys[number]) => {
    const rawValue = this.props.controller.currentBeatmap[key];
    let label: string = key;
    let value: string;

    switch (key) {
      case 'difficulty_rating':
        label = 'stars';
        value = formatStarRating(rawValue);
        break;
      case 'cs':
        if (this.props.controller.currentBeatmap.mode === 'mania') {
          label += '-mania';
        }
        break;
    }

    value ??= formatNumber(rawValue);

    return (
      <div key={key} className='beatmapset-header-v2__stat'>
        <span className='beatmapset-header-v2__stat-label'>{trans(`beatmapsets.show.stats.${label}`)}</span>
        <span className='beatmapset-header-v2__stat-value'>{value}</span>
        {this.renderBar(rawValue / 10, key === 'difficulty_rating' ? 'stars' : undefined)}
      </div>
    );
  };

  private renderSuccessRate() {
    const beatmap = this.props.controller.currentBeatmap;

    if (beatmap.playcount === 0) {
      return null;
    }

    const successPercent = beatmap.passcount / Math.max(1, beatmap.playcount);

    return (
      <div className='beatmapset-header-v2__rating-block'>
        <div className='beatmapset-header-v2__rating-header'>
          <span className='beatmapset-header-v2__rating-label'>{trans('beatmapsets.show.info.success-rate')}</span>
          <span
            className='beatmapset-header-v2__rating-meta'
            title={transChoice('beatmapsets.show.info.success_rate_plays', beatmap.playcount, {
              passes: formatNumber(beatmap.passcount),
            })}
          >
            {formatNumber(successPercent, 2, { style: 'percent' })}
          </span>
        </div>
        <div
          className='beatmapset-header-v2__rating-values'
          title={transChoice('beatmapsets.show.info.success_rate_plays', beatmap.playcount, {
            passes: formatNumber(beatmap.passcount),
          })}
        >
          <span>{formatNumber(beatmap.passcount)} / {formatNumber(beatmap.playcount)}</span>
        </div>
        {this.renderBar(successPercent, 'rating')}
      </div>
    );
  }
}
