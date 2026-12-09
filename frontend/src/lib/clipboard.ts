/** Clipboard में copy (http पर कुछ browsers मना कर सकते हैं — तब user को बताओ) */
export function copyText(text: string, onDone: (message: string, ok: boolean) => void) {
  void navigator.clipboard.writeText(text).then(
    () => onDone('Copied to clipboard.', true),
    () => onDone('Could not copy — please select and copy manually.', false),
  )
}
