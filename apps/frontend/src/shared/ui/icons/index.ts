import { defineComponent, h } from 'vue';
import AppIcon from './AppIcon.vue';

// Named components keep dynamic component props and existing UI call sites typed.
// Artwork is stored once in a same-origin SVG sprite, never fetched from a CDN.
function icon(name: string) {
  return defineComponent({
    name: `Icon${name}`,
    props: { size: { type: [Number, String], default: 24 } },
    setup: (props) => () => h(AppIcon, { name, size: props.size }),
  });
}

export { AppIcon };
export const Building2 = icon('building');
export const Check = icon('check');
export const ChevronDown = icon('chevron-down');
export const Calendar = icon('calendar');
export const Clock = icon('clock');
export const ChevronLeft = icon('chevron-left');
export const ChevronRight = icon('chevron-right');
export const CircleAlert = icon('alert-circle');
export const CircleCheck = icon('check-circle');
export const Earth = icon('earth');
export const Eye = icon('eye');
export const EyeOff = icon('eye-off');
export const ImageIcon = icon('image');
export const Inbox = icon('inbox');
export const Info = icon('info');
export const Layers = icon('layers');
export const LayoutGrid = icon('grid');
export const LoaderCircle = icon('spinner');
export const LogIn = icon('login');
export const LogOut = icon('logout');
export const MailCheck = icon('mail');
export const Moon = icon('moon');
export const Pencil = icon('pencil');
export const Plus = icon('plus');
export const CircleHelp = icon('question-circle');
export const RotateCw = icon('restart');
export const ShieldCheck = icon('shield-check');
export const Settings = icon('settings');
export const Sun = icon('sun');
export const Tag = icon('tag');
export const Trash2 = icon('trash');
export const TriangleAlert = icon('alert-triangle');
export const X = icon('close');

export const Bell = icon('bell');
export const BellOff = icon('bell-off');
export const People = icon('people');
export const Message = icon('message');
export const Home = icon('home');
export const Upload = icon('upload');
export const User = icon('user');
export const UserPlus = icon('user-plus');
export const Book = icon('book');
export const Search = icon('search');
export const Command = icon('command');
export const Undo2 = icon('undo');
export const Archive = icon('archive');
export const Download = icon('download');
export const Copy = icon('copy');
export const Link = icon('link');
export const Paste = icon('paste');
export const Scissors = icon('scissors');
export const Share = icon('share');
export const FolderPlus = icon('folder-plus');
export const MoveFolder = icon('move-folder');
export const ArrowUp = icon('arrow-up');
export const ArrowDown = icon('arrow-down');
export const ArrowLeft = icon('arrow-left');
export const ChevronUp = icon('chevron-up');
export const MoreHorizontal = icon('more-horizontal');
export const Play = icon('play');
export const FlipHorizontal = icon('flip-horizontal');
export const Pause = icon('pause');
export const SkipBack = icon('skip-back');
export const SkipForward = icon('skip-forward');
export const Volume = icon('volume');
export const VolumeOff = icon('volume-off');
export const Fullscreen = icon('fullscreen');
export const ExitFullscreen = icon('exit-fullscreen');
export const ZoomIn = icon('zoom-in');
export const ZoomOut = icon('zoom-out');
export const Reply = icon('reply');
export const Forward = icon('forward');
export const Pin = icon('pin');
export const History = icon('history');
export const Star = icon('star');
export const StarOff = icon('star-off');
export const ReadAll = icon('read-all');
export const FolderOpen = icon('folder-open');
export const Send = icon('send');
export const PictureInPicture = icon('picture-in-picture');
export const ExternalLink = icon('external-link');
export const ArrowRight = icon('arrow-right');
export const Confetti = icon('confetti');
export const FileText = icon('file-text');
export const Heart = icon('heart');
export const Like = icon('like');
export const Microphone = icon('microphone');
export const Minus = icon('minus');
export const Paperclip = icon('paperclip');
export const Reaction = icon('reaction');
export const Hands = icon('hands');
export const Stop = icon('stop');
export const TransferHorizontal = icon('transfer-horizontal');
export const VideoCamera = icon('video-camera');
export const Record = icon('record');
export const Reorder = icon('reorder');
