import { useEffect, useState } from 'react';

export function useHasMore(axis: 'x' | 'y') {
  const [content, setContent] = useState<HTMLElement | null>(null);
  const [hasMore, setHasMore] = useState(false);

  useEffect(() => {
    const scroller = content?.parentElement;
    if (!content || !scroller) {
      return;
    }

    const update = () =>
      setHasMore(
        axis === 'x'
          ? scroller.scrollWidth - scroller.clientWidth - scroller.scrollLeft > 1
          : scroller.scrollHeight - scroller.clientHeight - scroller.scrollTop > 1,
      );
    const observer = new ResizeObserver(update);

    update();
    observer.observe(scroller);
    observer.observe(content);
    scroller.addEventListener('scroll', update, { passive: true });

    return () => {
      observer.disconnect();
      scroller.removeEventListener('scroll', update);
    };
  }, [axis, content]);

  return { contentRef: setContent, hasMore };
}
