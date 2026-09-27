import { useEffect, useState } from 'react';

/** Match WP admin menu width: expanded ≈160px, folded ≈36px. */
export function useWpAdminMenuOffset() {
  const [leftPx, setLeftPx] = useState(() =>
    typeof document !== 'undefined' && document.body.classList.contains('folded') ? 36 : 160,
  );

  useEffect(() => {
    const update = () => {
      setLeftPx(document.body.classList.contains('folded') ? 36 : 160);
    };
    update();
    const observer = new MutationObserver(update);
    observer.observe(document.body, { attributes: true, attributeFilter: ['class'] });
    return () => observer.disconnect();
  }, []);

  return leftPx;
}
