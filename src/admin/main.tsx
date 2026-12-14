import { createRoot } from 'react-dom/client';
import { __ } from '@wordpress/i18n';
import './admin.css';

function SnapsayAdminApp(): React.JSX.Element {
  return (
    <div className="snapsay-admin-shell p-6">
      <h1 className="text-xl font-semibold">{__('Snapsay', 'snapsay')}</h1>
    </div>
  );
}

const mountEl = document.getElementById('snapsay-admin-root');
if (mountEl) {
  createRoot(mountEl).render(<SnapsayAdminApp />);
}
