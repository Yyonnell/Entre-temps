import { useEffect, useState } from 'react';

/** Navigation de l'administration sans rechargement (History API). */
export function navigate(path: string): void {
  if (location.pathname === path) return;
  history.pushState(null, '', path);
  window.dispatchEvent(new Event('gestion:navigate'));
}

export function usePath(): string {
  const [path, setPath] = useState(location.pathname);
  useEffect(() => {
    const update = () => setPath(location.pathname);
    window.addEventListener('popstate', update);
    window.addEventListener('gestion:navigate', update);
    return () => {
      window.removeEventListener('popstate', update);
      window.removeEventListener('gestion:navigate', update);
    };
  }, []);
  return path;
}
