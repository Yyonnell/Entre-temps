import type { ReactNode } from 'react';

/** Icônes au trait communes à la gestion et à la carte des invités. */
export type IconName =
  | 'home' | 'more'
  | 'bottle' | 'plus' | 'check' | 'chart' | 'glass' | 'event' | 'guests' | 'reviews' | 'qr' | 'idea'
  | 'compare' | 'notebook' | 'radar' | 'gear'
  | 'import' | 'backup' | 'ai' | 'settings' | 'lock' | 'heart' | 'bow' | 'scan' | 'alert' | 'search' | 'user' | 'logout' | 'download' | 'comment' | 'tiles' | 'list' | 'expand' | 'trash' | 'replace' | 'camera' | 'link' | 'pencil' | 'eye' | 'phone' | 'tag' ;

const PATHS: Record<IconName, ReactNode> = {
  home: <path d="M3 11l9-7 9 7M5 10v10h5v-6h4v6h5V10" />,
  more: <path d="M5 12h.01M12 12h.01M19 12h.01" />,
  bottle: <path d="M10 2h4v4l1.5 2.5A3 3 0 0 1 16 10v10a2 2 0 0 1-2 2h-4a2 2 0 0 1-2-2V10a3 3 0 0 1 .5-1.5L10 6zM8 13h8" />,
  plus: <path d="M12 4v16M4 12h16" />,
  check: <path d="M12 3l7 3v5c0 5-3 8-7 10-4-2-7-5-7-10V6zM8.5 12l2.5 2.5 4.5-5" />,
  chart: <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />,
  glass: <path d="M7 3h10l-1 8a4 4 0 0 1-8 0zM12 15v5M8 21h8" />,
  event: <path d="M4 6h16v14H4zM4 10h16M8 3v5M16 3v5M8 14h3" />,
  guests: <path d="M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2 20c0-3.5 3-6 7-6s7 2.5 7 6M16 4a3.5 3.5 0 0 1 0 7M18 14c2.4.6 4 2.9 4 6" />,
  reviews: <path d="M4 4h16v12H9l-5 4zM8 9h8M8 12h5" />,
  qr: <path d="M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h3v3h-3zM20 14v3M14 20h7M6 6h1M17 6h1M6 17h1" />,
  idea: <path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2V16h5v-.1c0-.8.4-1.5 1-2A6 6 0 0 0 12 3z" />,
  compare: <path d="M4 8h15M15 4l4 4-4 4M20 16H5M9 12l-4 4 4 4" />,
  notebook: <path d="M6 3h13v18H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zM8 3v18M12 8h4M12 12h4" />,
  radar: <path d="M12 3l8.5 6.2-3.2 10H6.7l-3.2-10zM12 8l4 3-1.5 4.5h-4.5L8.5 11z" />,
  gear: <path d="M12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7zM10.3 3h3.4l.5 2.6 1.9.8 2.2-1.5 2.4 2.4-1.5 2.2.8 1.9 2.6.5v3.4l-2.6.5-.8 1.9 1.5 2.2-2.4 2.4-2.2-1.5-1.9.8-.5 2.6h-3.4l-.5-2.6-1.9-.8-2.2 1.5-2.4-2.4 1.5-2.2-.8-1.9L1.4 13.7v-3.4L4 9.8l.8-1.9-1.5-2.2 2.4-2.4 2.2 1.5 1.9-.8z" />,
  import: <path d="M12 3v12M7 10l5 5 5-5M4 21h16" />,
  backup: <path d="M5 3h11l3 3v15H5zM8 3v6h7V3M8 21v-7h8v7" />,
  ai: <path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 17l.8 2.2L22 20l-2.2.8L19 23l-.8-2.2L16 20l2.2-.8z" />,
  settings: <path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0M16 4v4M10 10v4M18 16v4" />,
  lock: <path d="M6 11h12v10H6zM8 11V7a4 4 0 0 1 8 0v4M12 15v2" />,
  /* Nœud papillon de Charles (direction artistique du 01.01) : le même dessin partout où il est identifié. */
  bow: <path d="M10.1 10.9L5 7.9C3.6 7.1 2.8 7.3 2.3 8.7c-.7 2.2-.7 4.6 0 6.8.5 1.4 1.3 1.6 2.7.8l5.1-3.1M13.9 10.9L19 7.9c1.4-.8 2.2-.6 2.7.8.7 2.2.7 4.6 0 6.8-.5 1.4-1.3 1.6-2.7.8l-5.1-3.1M11.3 10.2h1.4a1.2 1.2 0 0 1 1.2 1.2v1.3a1.2 1.2 0 0 1-1.2 1.2h-1.4a1.2 1.2 0 0 1-1.2-1.2v-1.3a1.2 1.2 0 0 1 1.2-1.2zM5.6 11.5c1.3.7 2.9 1 4.5.9M18.4 11.5c-1.3.7-2.9 1-4.5.9" />,
  scan: <path d="M4 8V4h4M16 4h4v4M20 16v4h-4M8 20H4v-4M8 8h2v2H8zM14 8h2v2h-2zM8 14h2v2H8zM14 14h2v2h-2z" />,
  alert: <path d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 7.5v5.5M12 16.5h.01" />,
  search: <path d="M10.5 4a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zM15.5 15.5L21 21" />,
  user: <path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21c0-4 3.5-6.5 8-6.5s8 2.5 8 6.5" />,
  logout: <path d="M10 4H5v16h5M15 8l4 4-4 4M19 12H9" />,
  download: <path d="M12 3v12M7 10l5 5 5-5M4 21h16" />,
  comment: <path d="M4 5h16v11H10l-5 4v-4H4z" />,
  tiles: <path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z" />,
  list: <path d="M4 6h16M4 12h16M4 18h16" />,
  expand: <path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5" />,
  trash: <path d="M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14M10 11v6M14 11v6" />,
  replace: <path d="M4 11a8 8 0 0 1 14-5l2 2M20 4v4h-4M20 13a8 8 0 0 1-14 5l-2-2M4 20v-4h4" />,
  camera: <path d="M3 7h4l2-3h6l2 3h4v13H3zM12 9.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7z" />,
  link: <path d="M10 14a4 4 0 0 0 6 .5l3-3a4 4 0 0 0-5.6-5.6L12 7.3M14 10a4 4 0 0 0-6-.5l-3 3a4 4 0 0 0 5.6 5.6l1.4-1.4" />,
  pencil: <path d="M4 20h4L20 8l-4-4L4 16zM14 6l4 4" />,
  eye: <path d="M2 12c2.6-4.3 6-6.5 10-6.5s7.4 2.2 10 6.5c-2.6 4.3-6 6.5-10 6.5S4.6 16.3 2 12zM12 9.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z" />,
  phone: <path d="M7 2.5h10a1 1 0 0 1 1 1v17a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1v-17a1 1 0 0 1 1-1zM10.5 18.5h3" />,
  tag: <path d="M4 4h8l8.5 8.5-8 8L4 12zM8 8h.01" />,
  heart: <path d="M12 20s-7-4.4-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.6-7 10-7 10z" />,
};

export function Icon({ name, className = 'tile-icon' }: { name: IconName; className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      {PATHS[name]}
    </svg>
  );
}
