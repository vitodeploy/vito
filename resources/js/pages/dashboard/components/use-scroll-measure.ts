import { useLayoutEffect, useState } from 'react';

export function useScrollMeasure<T extends number | boolean>(measure: (scroller: HTMLElement, content: HTMLElement) => T | null) {
  const [content, setContent] = useState<HTMLElement | null>(null);
  const [value, setValue] = useState<T | null>(null);
  const isEmpty = value === null;

  useLayoutEffect(() => {
    const scroller = content?.parentElement;
    if (!content || !scroller) {
      return;
    }

    const update = () => setValue(measure(scroller, content));
    const observer = new ResizeObserver(update);

    update();
    observer.observe(scroller);
    observer.observe(content);
    scroller.addEventListener('scroll', update, { passive: true });

    return () => {
      observer.disconnect();
      scroller.removeEventListener('scroll', update);
    };
  }, [measure, content, isEmpty]);

  return { contentRef: setContent, value };
}
