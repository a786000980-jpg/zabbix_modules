<?php declare(strict_types=1);

namespace Modules\SwitchVisual\Actions;

use CController;
use CControllerResponseData;

/**
 * AJAX endpoint: persists the chassis drag order per widget uid.
 *
 * Called by widget JS after a drag. Writes data/order_<uid>.json so the view
 * can render the saved sequence on every refresh (see views/widget.view.php).
 *
 * Reached through zabbix.php?action=widget.switchvisual.saveorder — Zabbix
 * enforces the login session before this controller runs (the retired
 * standalone order_save.php had no session gate at all).
 */
class WidgetSaveOrder extends CController {

    protected function init(): void {
        // Same as WidgetSparkline: the fetch() from the widget JS carries no
        // CSRF token. Exposure is limited to panel sort-order JSON files.
        $this->disableCsrfValidation();
    }

    protected function checkInput(): bool {
        return $this->validateInput([
            'uid'   => 'required|string',
            'order' => 'required|string',
        ]);
    }

    protected function checkPermissions(): bool {
        return $this->getUserType() >= USER_TYPE_ZABBIX_USER;
    }

    protected function doAction(): void {
        // uid is the view's swi+7hex widget hash — anything else is junk
        $uid = (string) $this->getInput('uid', '');
        if (!preg_match('/^swi[0-9a-f]{7}$/', $uid)) {
            $this->jsonRespond(false, 'bad-uid');
            return;
        }

        $order = json_decode((string) $this->getInput('order', ''), true);
        if (!is_array($order)) {
            $this->jsonRespond(false, 'bad-input');
            return;
        }

        $clean = [];
        foreach ($order as $item) {
            if (is_string($item) && trim($item) !== '') {
                $clean[] = mb_substr(trim($item), 0, 128);
            }
        }

        $dir = dirname(__DIR__) . '/data';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            $this->jsonRespond(false, 'mkdir');
            return;
        }

        $payload = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($payload === false) {
            $this->jsonRespond(false, 'encode');
            return;
        }

		$file = $dir . '/order_' . $uid . '.json';
		// LOCK_EX: two dashboards saving at the same moment must not interleave
		$ok = @file_put_contents($file, $payload, LOCK_EX);

		if ($ok === false) {
			// Surface the real reason (almost always a data/ ownership problem
			// after re-extracting the module as root: dir ends up root:root and
			// www-data can no longer write). The widget JS shows this verbatim.
			$err = error_get_last();
			$this->jsonRespond(false, 'write: ' . ($err['message'] ?? 'unknown'));
			return;
		}

		$this->jsonRespond(true, '');
    }

    private function jsonRespond(bool $ok, string $error): void {
        $this->setResponse(new CControllerResponseData([
            'main_block' => json_encode(['success' => $ok, 'error' => $error]),
        ]));
    }
}
