import { useEffect } from 'react';

const PRO_URL = 'https://mycred.me/pricing/?utm_source=plugin&utm_medium=loyalty_widget_header';

/**
 * Legacy shim: upgrade CTAs now redirect directly.
 * Kept so any residual callers do not open a popup.
 */
const UpgradeDialog = ({ open, handleClose }) => {
  useEffect(() => {
    if (!open) {
      return;
    }
    window.open(PRO_URL, '_blank', 'noopener');
    if (typeof handleClose === 'function') {
      handleClose();
    }
  }, [open, handleClose]);

  return null;
};

export default UpgradeDialog;
