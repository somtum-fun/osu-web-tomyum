// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import BeatmapsetBadge from 'components/beatmapset-badge';
import BeatmapsetCover from 'components/beatmapset-cover';
import DifficultyBadge from 'components/difficulty-badge';
import PopupMenu from 'components/popup-menu';
import PopupMenuState from 'components/popup-menu-state';
import { ReportReportable } from 'components/report-reportable';
import StringWithComponent from 'components/string-with-component';
import UserLink from 'components/user-link';
import BeatmapExtendedJson from 'interfaces/beatmap-extended-json';
import UserJson from 'interfaces/user-json';
import { route } from 'laroute';
import { action, computed, makeObservable, observable } from 'mobx';
import { observer } from 'mobx-react';
import * as moment from 'moment';
import core from 'osu-core-singleton';
import * as React from 'react';
import { getDiffColour } from 'utils/beatmap-helper';
import { downloadLimited, getArtist, getTitle, makeSearchQueryOption, toggleFavourite } from 'utils/beatmapset-helper';
import { classWithModifiers } from 'utils/css';
import { formatDuration, formatNumber } from 'utils/html';
import { trans } from 'utils/lang';
import { present } from 'utils/string';
import { beatmapDownloadDirect, wikiUrl } from 'utils/url';
import BeatmapPicker from './beatmap-picker';
import Controller from './controller';
import Stats, { getRatingSummary } from './stats';

// TomYum's own beatmap sets start here (Beatmap.CustomIdFloor).
const customSetIdFloor = 10_000_000;

const favouritesToShow = 8;
const coverExpandedKey = 'beatmapset-cover-expanded';

function readCoverExpanded() {
  try {
    return localStorage.getItem(coverExpandedKey) === '1';
  } catch {
    return false;
  }
}

function statusIcon(type: 'storyboard' | 'video') {
  const iconClass = type === 'video' ? 'fas fa-film' : 'fas fa-image';

  return (
    <div
      className='beatmapset-status beatmapset-status--show-icon'
      title={trans(`beatmapsets.show.info.${type}`)}
    >
      <span className={iconClass} />
    </div>
  );
}

interface Props {
  controller: Controller;
}

// A mapper: someone with an account here (their profile and hover card), or an osu! user from the
// set's import (their osu! profile and avatar).
interface Person {
  avatarUrl: string | null;
  id: number;
  local: boolean;
  username: string;
}

@observer
export default class Header extends React.Component<Props> {
  @observable private coverExpanded = readCoverExpanded();
  private readonly downloadMenu = new PopupMenuState();
  private readonly moreMenu = new PopupMenuState();
  @observable private tagsExpanded = false;

  private get beatmapset() {
    return this.controller.beatmapset;
  }

  private get controller() {
    return this.props.controller;
  }

  // The set's creator: their account here, else who made it on osu! (the import), else their name
  // linked to an osu! profile search.
  @computed
  private get creator(): Person | string {
    const user = this.beatmapset.user;
    if (user?.id != null && user.id > 0) {
      return { avatarUrl: user.avatar_url ?? null, id: user.id, local: true, username: user.username };
    }

    const osuCreator = this.beatmapset.tomyum_mappers?.creator;
    if (osuCreator != null) {
      return { avatarUrl: `https://a.ppy.sh/${osuCreator.id}`, id: osuCreator.id, local: false, username: osuCreator.username };
    }

    return this.beatmapset.creator;
  }

  @computed
  private get filteredFavourites() {
    let ret = this.beatmapset.recent_favourites;

    const user = core.currentUser;
    if (user != null) {
      ret = ret.filter((f) => f.id !== user.id);

      if (this.beatmapset.has_favourited) {
        ret.unshift(user);
      }
    }

    return ret.slice(0, favouritesToShow);
  }

  @computed
  private get hasCommunityStats() {
    const beatmap = this.controller.currentBeatmap;
    const hasRatings = this.beatmapset.is_scoreable && getRatingSummary(this.beatmapset.ratings).total > 0;

    return this.beatmapset.play_count > 0
      || beatmap.playcount > 0
      || this.beatmapset.favourite_count > 0
      || hasRatings;
  }

  @computed
  private get nominatorPeople(): Person[] {
    if (this.nominators.length > 0) {
      return this.nominators.map((user) => ({ avatarUrl: user.avatar_url ?? null, id: user.id, local: true, username: user.username }));
    }

    // TomYum: nominators known only from osu!, with their osu! profiles and avatars.
    return (this.beatmapset.tomyum_nominators ?? []).map((user) => ({
      avatarUrl: `https://a.ppy.sh/${user.id}`,
      id: user.id,
      local: false,
      username: user.username,
    }));
  }

  @computed
  private get nominators() {
    const ret: UserJson[] = [];
    const usersById = this.controller.usersById;
    for (const nomination of this.beatmapset.current_nominations) {
      const user = usersById[nomination.user_id];
      if (user != null) {
        ret.push(user);
      }
    }

    return ret;
  }

  @computed
  private get tags() {
    return [...this.controller.tags.userTags.map((tag) => tag.name), ...this.controller.tags.mapperTags];
  }

  constructor(props: Props) {
    super(props);

    makeObservable(this);
  }

  render() {
    const beatmap = this.controller.hoveredBeatmap ?? this.controller.currentBeatmap;
    const hasCommunityStats = this.hasCommunityStats;

    return (
      <div
        className='beatmapset-header-v2'
        style={{ '--diff': getDiffColour(beatmap.difficulty_rating) } as React.CSSProperties}
      >
        {this.renderCover()}

        <div className='beatmapset-header-v2__head'>
          <div className='beatmapset-header-v2__song'>
            {this.renderTitle()}
          </div>
          {this.renderActions()}
        </div>

        {this.renderAvailabilityInfo()}

        <div className='beatmapset-header-v2__difficulty-band'>
          {this.renderDifficulty()}
          <BeatmapPicker controller={this.controller} renderMappers={this.renderMappedBy} />
        </div>

        <div className='beatmapset-header-v2__body'>
          {this.renderFailStrip()}

          <div className={classWithModifiers('beatmapset-header-v2__columns', { 'two-col': !hasCommunityStats })}>
            {this.renderDetails()}
            <Stats controller={this.controller} part='numbers' />
            {hasCommunityStats && (
              <Stats
                controller={this.controller}
                favourites={this.filteredFavourites}
                part='ratings'
              />
            )}
          </div>
        </div>
      </div>
    );
  }

  // Only return difficulty mappers when they add information beyond the set creator
  // (e.g. guest difficulties or multi-mapper collabs), avoiding redundant repetition.
  private difficultyMappers(beatmap: Controller['currentBeatmap']): Person[] {
    const mappers = this.mappers(beatmap);
    if (mappers.length === 1 && this.isSameAsCreator(mappers[0])) {
      return [];
    }

    return mappers;
  }

  @action
  private readonly handleCoverToggle = () => {
    this.coverExpanded = !this.coverExpanded;

    try {
      localStorage.setItem(coverExpandedKey, this.coverExpanded ? '1' : '0');
    } catch {
      // the cover just won't be remembered
    }
  };

  private readonly handleFavouriteClick = () => {
    toggleFavourite(this.beatmapset);
  };

  @action
  private readonly handleTagsToggle = () => {
    this.tagsExpanded = !this.tagsExpanded;
  };

  private isSameAsCreator(person: Person): boolean {
    const creator = this.creator;
    if (typeof creator === 'string') {
      return person.username.toLowerCase() === creator.toLowerCase();
    }

    return (person.local === creator.local && person.id === creator.id)
      || person.username.toLowerCase() === creator.username.toLowerCase();
  }

  // A difficulty's mappers: their accounts here, else who made it on osu! (the import).
  private mappers(beatmap: Controller['currentBeatmap']): Person[] {
    const local = this.controller.owners(beatmap)
      .filter((user) => user.id > 0)
      .map((user) => ({ avatarUrl: user.avatar_url, id: user.id, local: true, username: user.username }));
    if (local.length > 0) return local;

    return (this.beatmapset.tomyum_mappers?.beatmaps[beatmap.id] ?? [])
      .map((user) => ({ avatarUrl: `https://a.ppy.sh/${user.id}`, id: user.id, local: false, username: user.username }));
  }

  // Primary actions placed right alongside the song title & artist.
  private renderActions() {
    const currentUser = core.currentUser;
    const canDownload = currentUser != null && !this.beatmapset.availability.download_disabled;
    const legacyScoreOnly = core.userPreferences.get('legacy_score_only');

    return (
      <div className='beatmapset-header-v2__actions'>
        {currentUser == null ? (
          <button className='beatmapset-header-v2__button beatmapset-header-v2__button--primary js-user-link' type='button'>
            <span className='fas fa-lock' />
            <span>{trans('beatmapsets.show.details.login_required.top')}</span>
          </button>
        ) : canDownload && (
          <>
            {this.beatmapset.video ? (
              <>
                <button
                  ref={this.downloadMenu.setButtonRef}
                  className='beatmapset-header-v2__button beatmapset-header-v2__button--primary'
                  onClick={this.downloadMenu.toggle}
                  type='button'
                >
                  <span className='fas fa-download' />
                  <span>{trans('beatmapsets.show.details.download._')}</span>
                  <span className='fas fa-angle-down' />
                </button>
                <PopupMenu direction='right' skipButton state={this.downloadMenu}>
                  {this.renderDownloadMenu}
                </PopupMenu>
              </>
            ) : (
              <a
                className='beatmapset-header-v2__button beatmapset-header-v2__button--primary'
                href={route('beatmapsets.download', { beatmapset: this.beatmapset.id })}
              >
                <span className='fas fa-download' />
                <span>{trans('beatmapsets.show.details.download._')}</span>
              </a>
            )}

            <a
              className='beatmapset-header-v2__button beatmapset-header-v2__button--secondary'
              href={currentUser.is_supporter || !legacyScoreOnly ? beatmapDownloadDirect(this.controller.currentBeatmap.id) : route('support-the-game')}
            >
              <span className='fas fa-play' />
              <span>{trans(`beatmapsets.show.details.download.${legacyScoreOnly ? 'direct' : 'lazer'}`)}</span>
            </a>
          </>
        )}

        <button
          aria-label={currentUser == null
            ? trans('beatmapsets.show.details.favourite_login')
            : trans(`beatmapsets.show.details.${this.beatmapset.has_favourited ? 'unfavourite' : 'favourite'}`)}
          aria-pressed={this.beatmapset.has_favourited}
          className={`${classWithModifiers('beatmapset-header-v2__button', 'favourite', { active: this.beatmapset.has_favourited })}${currentUser == null ? ' js-user-link' : ''}`}
          onClick={currentUser == null ? undefined : this.handleFavouriteClick}
          type='button'
        >
          <span className={`beatmapset-header-v2__favourite-icon ${this.beatmapset.has_favourited ? 'fas' : 'far'} fa-heart`} />
          <span>{formatNumber(this.beatmapset.favourite_count)}</span>
        </button>

        {/* TomYum: the same set on osu.ppy.sh (not for sets uploaded here, ids from 10,000,000). */}
        {this.beatmapset.id < customSetIdFloor && (
          <a
            className='beatmapset-header-v2__button beatmapset-header-v2__button--subtle'
            href={`https://osu.ppy.sh/beatmapsets/${this.beatmapset.id}#${this.controller.currentBeatmap.mode}/${this.controller.currentBeatmap.id}`}
            rel='noopener noreferrer'
            target='_blank'
            title='Open this beatmap on osu.ppy.sh'
          >
            <span>osu.ppy.sh</span>
            <span className='fas fa-external-link-alt' />
          </a>
        )}

        <button
          ref={this.moreMenu.setButtonRef}
          aria-label='More options'
          className='beatmapset-header-v2__button beatmapset-header-v2__button--more'
          onClick={this.moreMenu.toggle}
          type='button'
        >
          <span className='fas fa-ellipsis-h' />
        </button>
        <PopupMenu direction='left' skipButton state={this.moreMenu}>
          {this.renderMoreMenu}
        </PopupMenu>
      </div>
    );
  }

  private renderAvailabilityInfo() {
    if (!downloadLimited(this.beatmapset)) return;

    let label: string;
    let href: string | null;

    if (this.beatmapset.availability.download_disabled) {
      label = trans('beatmapsets.availability.disabled');
    } else {
      if (this.beatmapset.availability.more_information === 'rule_violation') {
        label = trans('beatmapsets.availability.rule_violation');
        href = `${wikiUrl('Rules')}#beatmap-submission-rules`;
      } else {
        label = trans('beatmapsets.availability.parts-removed');
      }
    }

    href ??= this.beatmapset.availability.more_information;

    return (
      <div className='beatmapset-header-v2__availability'>
        {label}
        {href != null && (
          <>
            {' '}
            <a href={href} rel='noreferrer' target='_blank'>
              {trans('beatmapsets.availability.more-info')}
            </a>
          </>
        )}
      </div>
    );
  }

  // The cover, folded to a strip by default: status, explicit/AI and video/storyboard pills on the
  // left, song preview and fold toggle on the right.
  private renderCover() {
    return (
      <div className={classWithModifiers('beatmapset-header-v2__cover', { expanded: this.coverExpanded })}>
        <BeatmapsetCover
          beatmapset={this.beatmapset}
          forceShowNsfw // check already covered by parent component
          modifiers='full'
          size='cover'
        />

        <div className='beatmapset-header-v2__cover-pills'>
          <a
            className='beatmapset-header-v2__status'
            href={this.statusToWikiLink(this.controller.currentBeatmap.status)}
            style={{
              '--bg': `hsl(var(--beatmapset-${this.controller.currentBeatmap.status}-bg-hsl))`,
              '--colour': `var(--beatmapset-${this.controller.currentBeatmap.status}-colour)`,
            } as React.CSSProperties}
          >
            {trans(`beatmapsets.show.status.${this.controller.currentBeatmap.status}`)}
          </a>
          {this.beatmapset.nsfw && (
            <span className='beatmapset-header-v2__explicit'>{trans('beatmapsets.nsfw_badge.label')}</span>
          )}
          {this.beatmapset.ai_generated && (
            <a className='beatmapset-header-v2__ai' href='/wiki/Rules/AI_policy'>
              {trans('beatmapsets.ai_badge.label')}
            </a>
          )}
          {this.beatmapset.video && statusIcon('video')}
          {this.beatmapset.storyboard && statusIcon('storyboard')}
        </div>

        <div className='beatmapset-header-v2__cover-buttons'>
          <button
            aria-label='Preview song'
            className='beatmapset-header-v2__preview js-audio--play js-audio--player'
            data-audio-url={this.beatmapset.preview_url}
            type='button'
          >
            <span className='play-button' />
            <span className='beatmapset-header-v2__preview-elapsed' />
          </button>

          <button
            aria-label={this.coverExpanded ? 'Fold the cover' : 'Show the cover'}
            className='beatmapset-header-v2__cover-toggle'
            onClick={this.handleCoverToggle}
            title={this.coverExpanded ? 'Fold the cover' : 'Show the cover'}
            type='button'
          >
            <span className={this.coverExpanded ? 'fas fa-chevron-up' : 'fas fa-chevron-down'} />
          </button>
        </div>
      </div>
    );
  }

  private renderCreator() {
    const creator = this.creator;

    if (typeof creator !== 'string') return this.renderPerson(creator);

    // A set uploaded here (our own id range) whose mapper has no account here isn't from osu!: no link.
    if (this.beatmapset.id >= customSetIdFloor) return creator;

    return (
      <a className='beatmapset-header-v2__link' href={`https://osu.ppy.sh/users/${encodeURIComponent(creator)}`}>
        {creator}
      </a>
    );
  }

  private renderDate(date: string | null) {
    return date == null ? null : moment(date).format('DD MMM YYYY');
  }

  private renderDetail(label: string, value: React.ReactNode, plain = false) {
    return (
      <>
        <div className='beatmapset-header-v2__detail-label'>{label}</div>
        <div className={classWithModifiers('beatmapset-header-v2__detail-value', { plain })}>{value}</div>
      </>
    );
  }

  // Metadata section: source, genre, language, dates, nominators, beatmap packs, tags.
  private renderDetails() {
    const ranked = this.beatmapset.ranked > 0;
    const statusDateLabel = ranked
      ? `${this.beatmapset.status.charAt(0).toUpperCase()}${this.beatmapset.status.slice(1)}`
      : 'Updated';
    const submittedDate = this.renderDate(this.beatmapset.submitted_date);
    const statusDate = this.renderDate(ranked ? this.beatmapset.ranked_date : this.beatmapset.last_updated);
    const nominators = this.nominatorPeople;

    return (
      <section className='beatmapset-header-v2__section beatmapset-header-v2__details'>
        <h2 className='beatmapset-header-v2__section-title'>Metadata</h2>
        <div className='beatmapset-header-v2__details-group'>
          {present(this.beatmapset.source) && this.renderDetail(trans('beatmapsets.show.info.source'), (
            <a
              className='beatmapset-header-v2__link'
              href={route('beatmapsets.index', { q: makeSearchQueryOption('source', this.beatmapset.source) })}
            >
              {this.beatmapset.source}
            </a>
          ))}
          {this.renderDetail(trans('beatmapsets.show.info.genre'), (
            <a className='beatmapset-header-v2__link' href={route('beatmapsets.index', { g: this.beatmapset.genre.id })}>
              {this.beatmapset.genre.name}
            </a>
          ))}
          {this.renderDetail(trans('beatmapsets.show.info.language'), (
            <a className='beatmapset-header-v2__link' href={route('beatmapsets.index', { l: this.beatmapset.language.id })}>
              {this.beatmapset.language.name}
            </a>
          ))}
          {submittedDate != null && this.renderDetail('Submitted', submittedDate, true)}
          {statusDate != null && this.renderDetail(statusDateLabel, statusDate, true)}
          {nominators.length > 0 && this.renderDetail(trans('beatmapsets.show.info.nominators'), (
            <span className='beatmapset-header-v2__people'>
              {nominators.map((person) => (
                <React.Fragment key={person.id}>{this.renderPerson(person)}</React.Fragment>
              ))}
            </span>
          ))}
          {this.beatmapset.pack_tags.length > 0 && this.renderDetail(trans('beatmapsets.show.info.pack_tags'), (
            this.beatmapset.pack_tags.map((pack, i) => (
              <React.Fragment key={pack}>
                {i > 0 && ', '}
                <a className='beatmapset-header-v2__link' href={route('packs.show', pack)}>{pack}</a>
              </React.Fragment>
            ))
          ))}
          {this.tags.length > 0 && this.renderDetail('Tags', this.renderTags())}
        </div>
      </section>
    );
  }

  // Prominent active/hovered difficulty line: ruleset icon, star badge, difficulty name,
  // guest/collab mapper (only if different from set creator), and length + BPM.
  private renderDifficulty() {
    const beatmap = this.controller.hoveredBeatmap ?? this.controller.currentBeatmap;
    const mappers = this.difficultyMappers(beatmap);
    const compact = mappers.length > 3;

    return (
      <div className='beatmapset-header-v2__difficulty'>
        <span className={`beatmapset-header-v2__mode-icon fal fa-extra-mode-${beatmap.mode}`} />
        <DifficultyBadge modifiers='beatmapset' rating={beatmap.difficulty_rating} />
        <span className='beatmapset-header-v2__version u-ellipsis-overflow'>{beatmap.version}</span>
        {mappers.length > 0 && (
          <span className='beatmapset-header-v2__mapped-by'>
            <StringWithComponent
              mappings={{
                mapper: (
                  <span className={classWithModifiers('beatmapset-header-v2__people', { compact })}>
                    {mappers.map((person) => <React.Fragment key={person.id}>{this.renderPerson(person, compact)}</React.Fragment>)}
                  </span>
                ),
              }}
              pattern={trans('beatmapsets.show.details.mapped_by')}
            />
          </span>
        )}

        {this.renderLength()}
      </div>
    );
  }

  private readonly renderDownloadMenu = () => {
    const id = this.beatmapset.id;

    return (
      <div className='simple-menu'>
        <a className='simple-menu__item' href={route('beatmapsets.download', { beatmapset: id })} onClick={this.downloadMenu.dismiss}>
          <span className='fas fa-download' />
          {` ${trans('beatmapsets.show.details.download._')} ${trans('beatmapsets.show.details.download.video')}`}
        </a>
        <a className='simple-menu__item' href={route('beatmapsets.download', { beatmapset: id, noVideo: 1 })} onClick={this.downloadMenu.dismiss}>
          <span className='fas fa-download' />
          {` ${trans('beatmapsets.show.details.download._')} ${trans('beatmapsets.show.details.download.no-video')}`}
        </a>
      </div>
    );
  };

  // Points of failure along the map: hidden cleanly when no fail/exit data is available.
  private renderFailStrip() {
    const failtimes = this.controller.currentBeatmap.failtimes;
    const fail = failtimes?.fail ?? [];
    const exit = failtimes?.exit ?? [];
    if (fail.length === 0 && exit.length === 0) return null;

    const length = Math.max(fail.length, exit.length);
    const totals: number[] = [];
    for (let i = 0; i < length; i++) {
      totals.push((fail[i] ?? 0) + (exit[i] ?? 0));
    }

    const max = Math.max(0, ...totals);
    if (max === 0) return null;

    return (
      <div className='beatmapset-header-v2__fail-wrap'>
        <div className='beatmapset-header-v2__fail-header'>
          <span className='beatmapset-header-v2__fail-label'>{trans('beatmapsets.show.info.points-of-failure')}</span>
        </div>
        <div className='beatmapset-header-v2__fail-strip' title={trans('beatmapsets.show.info.points-of-failure')}>
          {totals.map((total, i) => {
            const share = total / max;
            const modifier = share > 0.75 ? 'fail' : share > 0.5 ? 'exit' : share > 0.25 ? 'high' : share > 0.1 ? 'mid' : 'low';

            return <span key={i} className={`beatmapset-header-v2__fail-cell beatmapset-header-v2__fail-cell--${modifier}`} />;
          })}
        </div>
      </div>
    );
  }

  // Length and BPM of the difficulty being looked at, at the end of the difficulty line.
  private renderLength() {
    const beatmap = this.controller.hoveredBeatmap ?? this.controller.currentBeatmap;
    const bpmText = beatmap.bpm > 1000 ? '∞' : formatNumber(beatmap.bpm);
    const offset = this.beatmapset.offset;
    const bpmTitle = offset !== 0
      ? `${trans('beatmapsets.show.stats.bpm')} (${trans('beatmapsets.show.stats.offset', { offset: formatNumber(offset) })})`
      : trans('beatmapsets.show.stats.bpm');

    return (
      <span className='beatmapset-header-v2__length'>
        <span
          className='beatmapset-header-v2__length-item'
          title={trans('beatmapsets.show.stats.total_length', { hit_length: formatDuration(beatmap.hit_length) })}
        >
          <span className='beatmapset-header-v2__length-label'>Length</span>
          <span className='beatmapset-header-v2__length-value'>{formatDuration(beatmap.total_length)}</span>
        </span>
        <span className='beatmapset-header-v2__length-item' title={bpmTitle}>
          <span className='beatmapset-header-v2__length-label'>{trans('beatmapsets.show.stats.bpm')}</span>
          <span className='beatmapset-header-v2__length-value'>{bpmText}</span>
        </span>
      </span>
    );
  }

  // Guest/collab mappers for the difficulty dropdown (omits redundant set creator).
  private readonly renderMappedBy = (beatmap: BeatmapExtendedJson) => {
    const mappers = this.difficultyMappers(beatmap as Controller['currentBeatmap']);
    if (mappers.length === 0) return null;

    return (
      <StringWithComponent
        mappings={{
          mapper: mappers.map((person, i) => (
            <React.Fragment key={person.id}>
              {i > 0 && ', '}
              {this.renderPersonLink(person, person.username)}
            </React.Fragment>
          )),
        }}
        pattern={trans('beatmapsets.show.details.mapped_by')}
      />
    );
  };

  private readonly renderMoreMenu = () => (
    <div className='simple-menu'>
      <a className='simple-menu__item' href={route('beatmapsets.discussion', { beatmapset: this.beatmapset.id })}>
        <span className='fas fa-comments' />
        {` ${trans('beatmapsets.show.discussion')}`}
      </a>
      {core.currentUser != null && core.currentUser.id !== this.beatmapset.user_id && (
        <ReportReportable
          className='simple-menu__item'
          icon
          onFormOpen={this.moreMenu.dismiss}
          reportableId={this.beatmapset.id.toString()}
          reportableType='beatmapset'
          user={{ username: this.beatmapset.creator }}
        />
      )}
      {this.renderStaffSyncItems()}
    </div>
  );

  // A mapper's avatar and name (only the avatar when compact, the name on hover), linked to their
  // profile here (with its player card) or on osu!.
  private renderPerson(person: Person, compact = false) {
    const content = (
      <>
        <span
          className='beatmapset-header-v2__avatar'
          style={person.avatarUrl == null ? undefined : { backgroundImage: `url('${person.avatarUrl}')` }}
        />
        {!compact && person.username}
      </>
    );

    return person.local ? (
      <UserLink className='beatmapset-header-v2__person' user={{ id: person.id, username: person.username }}>
        {content}
      </UserLink>
    ) : (
      <a
        aria-label={compact ? person.username : undefined}
        className='beatmapset-header-v2__person'
        href={`https://osu.ppy.sh/users/${person.id}`}
        rel='noreferrer'
        target='_blank'
        title={compact ? person.username : undefined}
      >
        {content}
      </a>
    );
  }

  private renderPersonLink(person: Person, content: React.ReactNode) {
    return person.local ? (
      <UserLink className='beatmapset-header-v2__link' user={{ id: person.id, username: person.username }}>
        {content}
      </UserLink>
    ) : (
      <a className='beatmapset-header-v2__link' href={`https://osu.ppy.sh/users/${person.id}`} rel='noreferrer' target='_blank'>
        {content}
      </a>
    );
  }

  // TomYum: BNs, the NAT and admins open the BN panel for any set (including custom/AI sets), and on
  // osu!'s sets can re-sync details from bancho or restore osu!'s own status.
  private renderStaffSyncItems() {
    const user = core.currentUser;
    if (user == null || !(user.is_admin || user.is_bng || user.is_nat)) {
      return null;
    }

    const canApproveAi = this.beatmapset.ai_generated
      && this.beatmapset.status !== 'approved'
      && (user.is_admin || user.is_nat || user.is_full_bn);

    return (
      <>
        <a
          className='simple-menu__item'
          href={route('panel.bn.sets.show', { set: this.beatmapset.id })}
        >
          <span className='fas fa-sliders-h' />
          {' Manage in BN panel'}
        </a>
        {canApproveAi && (
          <a
            className='simple-menu__item'
            data-confirm='Approve all difficulties of this AI-generated beatmapset? (Use Manage in BN panel to approve individual difficulties.)'
            data-method='post'
            data-params='status=approved'
            href={route('panel.bn.sets.status', { set: this.beatmapset.id })}
            rel='nofollow'
          >
            <span className='fas fa-check-circle' />
            {' Approve AI beatmapset'}
          </a>
        )}
        {this.beatmapset.id < customSetIdFloor && (
          <>
            <a
              className='simple-menu__item'
              data-method='post'
              href={route('panel.bn.sets.refresh', { set: this.beatmapset.id })}
              rel='nofollow'
            >
              <span className='fas fa-sync-alt' />
              {' Sync from osu!'}
            </a>
            {(user.is_admin || user.is_nat || user.is_full_bn) && (
              <a
                className='simple-menu__item'
                data-confirm="Put every difficulty back to osu!'s own status? Statuses set here and the current nominations are dropped."
                data-method='post'
                data-params='status=bancho'
                href={route('panel.bn.sets.status', { set: this.beatmapset.id })}
                rel='nofollow'
              >
                <span className='fas fa-undo' />
                {" Status back to osu!'s"}
              </a>
            )}
          </>
        )}
      </>
    );
  }

  // Up to three lines of tags; the rest behind "…".
  private renderTags() {
    return (
      <div className={classWithModifiers('beatmapset-header-v2__tags', { expanded: this.tagsExpanded })}>
        <span className='beatmapset-header-v2__tags-list'>
          {this.tags.map((tag, i) => (
            <React.Fragment key={`${tag}-${i}`}>
              <a className='beatmapset-header-v2__link' href={route('beatmapsets.index', { q: makeSearchQueryOption('tag', tag) })}>
                {tag}
              </a>
              {' '}
            </React.Fragment>
          ))}
        </span>
        {this.tags.length > 8 && (
          <button
            aria-label={this.tagsExpanded ? 'Show fewer tags' : 'Show all tags'}
            className='beatmapset-header-v2__tags-toggle'
            onClick={this.handleTagsToggle}
            type='button'
          >
            {this.tagsExpanded ? <span className='fas fa-angle-up' /> : '…'}
          </button>
        )}
      </div>
    );
  }

  // Prominent stacked song title, artist subtitle, and single set creator line.
  private renderTitle() {
    return (
      <>
        <h1 className='beatmapset-header-v2__title'>
          <a
            className='beatmapset-header-v2__title-link'
            href={route('beatmapsets.index', { q: makeSearchQueryOption('title', getTitle(this.beatmapset)) })}
          >
            {getTitle(this.beatmapset)}
          </a>
          <BeatmapsetBadge beatmapset={this.beatmapset} type='featured_artist' />
          <BeatmapsetBadge beatmapset={this.beatmapset} type='spotlight' />
        </h1>
        <div className='beatmapset-header-v2__artist-row'>
          <a
            className='beatmapset-header-v2__artist'
            href={route('beatmapsets.index', { q: makeSearchQueryOption('artist', getArtist(this.beatmapset)) })}
          >
            {getArtist(this.beatmapset)}
          </a>
        </div>
        <div className='beatmapset-header-v2__created-by'>
          <StringWithComponent
            mappings={{ mapper: this.renderCreator() }}
            pattern={trans('beatmapsets.show.details.mapped_by')}
          />
        </div>
      </>
    );
  }

  private statusToWikiLink(status: string): string {
    let fragment: string;
    if (status === 'wip' || status === 'pending') {
      fragment = 'wip-and-pending';
    } else {
      fragment = status;
    }
    return wikiUrl(`Beatmap/Category#${fragment}`);
  }
}
