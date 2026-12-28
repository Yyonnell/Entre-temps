import { useState } from 'react';
import { createPortal } from 'react-dom';
import { Icon } from '../shared/Icon';
import { eventTokenFromLink } from './events';
import { Scanner } from './Scanner';

/** « Rejoindre une dégustation » : lecture du QR de l'événement par la caméra, même suite que par le lien. */
export function JoinTasting({ onScanned }: { onScanned: (token: string) => void }) {
  const [scanning, setScanning] = useState(false);
  return (
    <>
      <button type="button" className="btn carnet-join" onClick={() => setScanning(true)}>
        <Icon name="qr" className="tabbar-icon" />
        Rejoindre une dégustation
      </button>
      {scanning &&
        createPortal(
          <Scanner
            title="Rejoindre une dégustation"
            wrong="Ce QR code n’est pas celui d’une dégustation."
            read={eventTokenFromLink}
            onToken={(token) => {
              setScanning(false);
              onScanned(token);
            }}
            onClose={() => setScanning(false)}
          />,
          document.body,
        )}
    </>
  );
}
