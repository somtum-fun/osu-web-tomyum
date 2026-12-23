// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import Ruleset from 'interfaces/ruleset';
import UserJson from 'interfaces/user-json';
import UserKudosuJson from 'interfaces/user-kudosu-json';

export const profileExtraPages = [
  'beatmaps',
  'historical',
  'kudosu',
  'me',
  'medals',
  'recent_activity',
  'top_ranks',
  'account_standing',
] as const;

export type ProfileExtraPage = typeof profileExtraPages[number];

type UserExtendedDefaultIncludes =
  'country'
  | 'cover'
  | 'is_admin'
  | 'is_bng'
  | 'is_full_bn'
  | 'is_gmt'
  | 'is_limited_bn'
  | 'is_moderator'
  | 'is_nat'
  | 'is_restricted'
  | 'is_silenced';

interface UserExtendedAdditionalAttributes {
  discord: string | null;
  has_supported: boolean;
  tomyum_userpage_requirement?: 'require_supporter_tag' | 'require_play' | null;
  interests: string | null;
  join_date: string;
  kudosu: UserKudosuJson;
  location: string | null;
  max_blocks: number;
  max_friends: number;
  occupation: string | null;
  // TomYum: the song Last.fm says they are listening to (profile pages only).
  tomyum_listening?: { artist: string; image: string | null; title: string; url: string | null } | null;
  tomyum_lastfm?: boolean;
  // TomYum: linked accounts they show on their profile (account settings).
  tomyum_connections?: { kind: 'discord' | 'lastfm' | 'osu_bancho'; name: string; url: string }[];
  // TomYum: staff-only Admin / GMT user panel links when the viewer has access.
  tomyum_staff_urls?: { admin?: string; gmt?: string };
  playmode: Ruleset;
  playstyle: string[];
  post_count: number;
  profile_order: ProfileExtraPage[];
  profile_pinned_badge: string | null;
  title: string | null;
  title_url: string | null;
  twitter: string | null;
  website: string | null;
}

type UserExtendedJson = UserJson & Required<Pick<UserJson, UserExtendedDefaultIncludes>> & UserExtendedAdditionalAttributes;

export default UserExtendedJson;
