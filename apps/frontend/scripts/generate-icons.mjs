import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const directory = join(root, 'src/shared/ui/icons');
const pack = join(root, 'src/shared/Solar icons');
const solarLinear = {
  'alert-circle': 'ui/danger-circle',
  'alert-triangle': 'ui/danger-triangle',
  archive: 'notes/archive-minimalistic',
  'arrow-down': 'arrows/arrow-down',
  'arrow-left': 'arrows/arrow-left',
  'arrow-right': 'arrows/arrow-right',
  'arrow-up': 'arrows/arrow-up',
  bell: 'notifications/bell',
  'bell-off': 'notifications/bell-off',
  blocks: 'ui/blocks',
  book: 'school/book',
  briefcase: 'school/case-round',
  building: 'building/buildings-2',
  calendar: 'time/calendar',
  'call-end': 'call/call-dropped',
  check: 'ui/check',
  'check-circle': 'ui/check-circle',
  checklist: 'list/checklist',
  'chevron-down': 'arrows/alt-arrow-down',
  'chevron-left': 'arrows/alt-arrow-left',
  'chevron-right': 'arrows/alt-arrow-right',
  'chevron-up': 'arrows/alt-arrow-up',
  clock: 'time/clock-circle',
  'clipboard-list': 'notes/clipboard-list',
  close: 'ui/close',
  command: 'it/command',
  confetti: 'ui/confetti',
  copy: 'ui/copy',
  diploma: 'school/diploma',
  download: 'arrows-action/download',
  earth: 'astronomy/earth',
  'exit-fullscreen': 'video/quit-full-screen',
  'external-link': 'arrows/square-arrow-right-up',
  eye: 'security/eye',
  'eye-off': 'security/eye-closed',
  'file-text': 'files/file-text',
  'folder-open': 'folders/folder-open',
  'folder-plus': 'folders/add-folder',
  'folder-security': 'folders/folder-security',
  forward: 'arrows-action/forward',
  fullscreen: 'video/full-screen',
  grid: 'settings/widget',
  hands: 'users/user-hands',
  headphones: 'devices/headphones-round',
  heart: 'like/heart',
  history: 'time/history',
  home: 'ui/home-2',
  image: 'video/gallery-minimalistic',
  inbox: 'messages/inbox',
  info: 'ui/info-circle',
  keyboard: 'devices/keyboard',
  layers: 'tools/layers',
  like: 'like/like',
  link: 'text-formatting/link',
  lock: 'security/lock-keyhole',
  login: 'arrows-action/login-2',
  logout: 'arrows-action/logout-2',
  mail: 'messages/letter',
  message: 'messages/chat-round-line',
  microphone: 'video/microphone',
  minimize: 'arrows-action/minimize',
  minus: 'ui/minus',
  monitor: 'devices/monitor',
  moon: 'weather/moon',
  'more-horizontal': 'ui/menu-dots',
  'move-folder': 'folders/folder-with-files',
  paperclip: 'messages/paperclip',
  paste: 'notes/clipboard-paste',
  pause: 'video/pause',
  pencil: 'messages/pen-2',
  people: 'users/users-group-rounded',
  phone: 'call/phone-calling',
  'picture-in-picture': 'video/pip',
  pin: 'ui/pin',
  play: 'video/play',
  'flip-horizontal': 'tools/flip-horizontal',
  plus: 'ui/add',
  reaction: 'faces/smile-circle',
  'read-all': 'messages/check-read',
  record: 'video/record',
  reorder: 'ui/reorder',
  reply: 'arrows-action/reply',
  'question-circle': 'ui/question-circle',
  restart: 'arrows/restart',
  scissors: 'ui/scissors',
  'screen-share': 'arrows-action/screen-share',
  search: 'search/magnifier',
  send: 'messages/plane',
  server: 'devices/server-square',
  settings: 'settings/settings',
  share: 'ui/share',
  'shield-check': 'security/shield-check',
  'shield-star': 'security/shield-star',
  'skip-back': 'video/skip-previous',
  'skip-forward': 'video/skip-next',
  spinner: 'settings/loader',
  star: 'like/star',
  'star-off': 'like/star-off',
  stop: 'video/stop',
  sun: 'weather/sun',
  tag: 'money/tag',
  'text-selection': 'text-formatting/text-selection',
  'transfer-horizontal': 'arrows/transfer-horizontal',
  trash: 'ui/trash-bin-trash',
  tuning: 'settings/tuning',
  undo: 'arrows-action/undo-left',
  upload: 'arrows-action/upload',
  user: 'users/user-circle',
  'user-id': 'users/user-id',
  'user-minus': 'users/user-minus',
  'user-plus': 'users/user-plus',
  'video-camera': 'video/videocamera',
  'video-camera-off': 'video/videocamera-off',
  volume: 'video/volume-loud',
  'volume-off': 'video/volume-cross',
  wallet: 'money/wallet',
  'zoom-in': 'search/magnifier-zoom-in',
  'zoom-out': 'search/magnifier-zoom-out',
};

const names = Object.keys(solarLinear);
const symbols = names.map((id) => {
  if (!/^[a-z][a-z0-9-]*$/.test(id)) throw new Error(`Invalid icon name: ${id}`);
  const [category, name] = solarLinear[id].split('/');
  const file = join(pack, category, 'Linear', name + '.svg');
  const source = readFileSync(file, 'utf8')
    .replace(/\r\n/g, '\n')
    .trim()
    .replace(/#1c274c\b/gi, 'currentColor');
  const match = /^<svg\b([^>]*)>([\s\S]*)<\/svg>$/.exec(source);
  if (match === null || !/viewBox="0 0 24 24"/.test(match[1]))
    throw new Error(`Invalid SVG: ${file}`);
  if (
    /<(?:script|foreignObject|style|image)\b|\bon[a-z]+\s*=|\bhref\s*=|\bid\s*=|url\s*\(/i.test(
      source,
    )
  ) {
    throw new Error(`Icon must contain only self-contained SVG artwork: ${file}`);
  }
  if (/#[0-9a-f]{3,8}\b/i.test(source)) throw new Error(`Use currentColor: ${file}`);
  return `  <symbol id="${id}" viewBox="0 0 24 24" fill="none">${match[2].trim()}</symbol>`;
});
const output = `<!-- Generated by npm run generate:icons. Solar artwork: ./NOTICE.md -->\n<svg xmlns="http://www.w3.org/2000/svg">\n${symbols.join('\n')}\n</svg>\n`;
const target = join(directory, 'sprite.svg');
const references = [
  ...readFileSync(join(directory, 'index.ts'), 'utf8').matchAll(/icon\('([^']+)'\)/g),
].map((match) => match[1]);
if (
  references.some((name) => !names.includes(name)) ||
  names.some((name) => !references.includes(name))
) {
  throw new Error('Named icon exports must match the selected SVG sources');
}
if (process.argv.includes('--check')) {
  if (readFileSync(target, 'utf8') !== output)
    throw new Error('SVG sprite is stale; run npm run generate:icons');
  const sourceRoot = join(root, 'src');
  const runtimeFiles = [
    'index.html',
    ...readdirSync(sourceRoot, { recursive: true })
      .filter((file) => /\.(vue|css|ts|html|json)$/.test(file) && !/\.(spec|test)\.ts$/.test(file))
      .map((file) => `src/${file.split(sep).join('/')}`),
    ...readdirSync(join(root, 'public'), { recursive: true })
      .filter((file) => /\.(js|css|html|webmanifest)$/.test(file))
      .map((file) => `public/${file.split(sep).join('/')}`),
  ];
  const runtimeSources = runtimeFiles.map((file) => ({ file, data: readFileSync(join(root, file), 'utf8') }));
  const emoji = /[\p{Extended_Pictographic}\p{Emoji_Presentation}]|\uFE0F|\u20E3/u;
  const emojiFiles = runtimeSources.filter(({ data }) => emoji.test(data)).map(({ file }) => file);
  if (emojiFiles.length > 0) {
    throw new Error(`Use Solar Linear icons instead of emoji in:\n${emojiFiles.join('\n')}`);
  }
  // These draw data (charts, QR modules or progress arcs), not interface icons.
  const vectorRenderers = new Set([
    'src/shared/ui/icons/AppIcon.vue',
    'src/modules/activity/typing/TypingResults.vue',
    'src/shared/ui/data/AppTimeSeries.vue',
    'src/shared/ui/media/QrCode.vue',
    'src/shared/ui/media/VideoNotePlayer.vue',
    'src/shared/ui/media/VideoNoteRecorder.vue',
  ]);
  const standaloneSvg = runtimeSources.filter(({ file, data }) =>
    /<svg\b/i.test(data) && !vectorRenderers.has(file),
  );
  if (standaloneSvg.length) {
    throw new Error(`Render UI icons through the Solar sprite:\n${standaloneSvg.map(({ file }) => file).join('\n')}`);
  }
  const remoteAsset = /(?:url\(\s*['"]?|@import\s*['"]|\s(?:src|srcset|poster)\s*=\s*['"]|<(?:link|use)\s+[^>]*?\bhref\s*=\s*['"]|\b(?:importScripts|new\s+Worker)\(\s*['"]|\b(?:from|import)\s+['"])(?:https?:)?\/\//i;
  const remoteSources = runtimeSources.filter(({ data }) => remoteAsset.test(data));
  if (remoteSources.length) {
    throw new Error(`Ship frontend assets locally:\n${remoteSources.map(({ file }) => file).join('\n')}`);
  }
  console.log(`PASS local SVG sprite: ${symbols.length} Solar Linear symbols, no remote asset references in frontend sources`);
} else {
  writeFileSync(target, output);
  console.log(`Generated ${symbols.length} local SVG symbols`);
}
