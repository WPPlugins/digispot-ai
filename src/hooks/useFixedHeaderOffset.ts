import { useEffect, useRef, useState } from 'react';

export const FIXED_HEADER_ATTR = 'data-digispot-fixed-header';

/**
 * Top padding for <main> so content starts right below the fixed desktop header.
 * Measured, because the header height varies (pills, wrapping) and other plugins'
 * admin output above the app (notices, Hello Dolly) shifts <main> but not the header.
 * Returns null while the fixed header is hidden (mobile) so CSS classes apply.
 */
export function useFixedHeaderOffset<T extends HTMLElement>() {
  const mainRef = useRef<T>(null);
  const [paddingTop, setPaddingTop] = useState<number | null>(null);

  useEffect(() => {
    const header = document.querySelector<HTMLElement>(`[${FIXED_HEADER_ATTR}]`);
    const main = mainRef.current;
    if (!header || !main) return;

    let frame = 0;
    const update = () => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(() => {
        const headerRect = header.getBoundingClientRect();
        if (headerRect.height === 0) {
          setPaddingTop(null);
          return;
        }
        const mainTop = main.getBoundingClientRect().top + window.scrollY;
        setPaddingTop(Math.max(0, Math.round(headerRect.bottom - mainTop)));
      });
    };

    update();
    const resizeObserver = new ResizeObserver(update);
    resizeObserver.observe(header);
    const wpBody = document.getElementById('wpbody-content');
    const mutationObserver = new MutationObserver(update);
    if (wpBody) {
      resizeObserver.observe(wpBody);
      mutationObserver.observe(wpBody, { childList: true });
    }
    window.addEventListener('resize', update);
    return () => {
      cancelAnimationFrame(frame);
      resizeObserver.disconnect();
      mutationObserver.disconnect();
      window.removeEventListener('resize', update);
    };
  }, []);

  return { mainRef, paddingTop };
}
