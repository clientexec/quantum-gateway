<?php
require_once 'modules/admin/models/PluginCallback.php';
require_once 'modules/billing/models/class.gateway.plugin.php';
require_once 'library/CE/NE_Network.php';
require_once 'library/CE/NE_PluginCollection.php';

class PluginQuantumCallback extends PluginCallback
{
    
    function processCallback()
    {
        // Execute PluginCallback::processCallback() first
        if (!parent::processCallback()) {
            return;
        }

        // ignore blank browser requests
        if (!isset($_GET['invoice_num']) || !isset($_GET['transID'])) {
            return;
        }
        
        $invoiceId = (string) $_GET['invoice_num'];
        $transId = (string) $_GET['transID'];

        if (!ctype_digit($invoiceId) || $transId === '') {
            CE_Lib::log(4, "Quantum callback ignored: invalid invoice number or transaction id");
            return;
        }

        $cPlugin = new Plugin($invoiceId, "quantum", $this->user);
        $cPlugin->setAction('charge');

        // Verification step to ensure transaction was approved.
        // Nothing from the request is applied to the invoice until Quantum confirms the transaction.
        $params = array(
                          "TransactionID"                                =>  $transId,
                          "plugin_quantum_Quantum Gateway RestrictKey"   =>  $this->settings->get('plugin_quantum_Quantum Gateway RestrictKey'),
                          "plugin_quantum_Quantum Gateway Username"      =>  $this->settings->get('plugin_quantum_Quantum Gateway Username'),
                       );

        $pluginCollection = new NE_PluginCollection('gateways', $this->user);
        $response = $pluginCollection->callFunction('quantum', 'ShowTransactionDetails', $params);

        if (!$response || !isset($response['QGWRequest']['#']['ResponseSummary'][0]['#']['Status'][0]['#'])) {
            CE_Lib::log(4, "Quantum callback verification failed");
            $cPlugin->ForwardUser(1);
            return;
        }

        if (strcasecmp($response['QGWRequest']['#']['ResponseSummary'][0]['#']['Status'][0]['#'], 'Success') !== 0) {
            CE_Lib::log(4, "Quantum callback verification failed: " . ($response['QGWRequest']['#']['ResponseSummary'][0]['#']['StatusDescription'][0]['#'] ?? ''));
            $cPlugin->ForwardUser(1);
            return;
        }

        CE_Lib::log(4, "Callback has been verified successfully");

        $result = $response['QGWRequest']['#']['Result'][0]['#'] ?? array();
        $description = (string) ($result['InvoiceDescription'][0]['#'] ?? '');
        $verifiedAmount = (string) ($result['Amount'][0]['#'] ?? '');
        $status = (string) ($result['Status'][0]['#'] ?? '');

        if (!preg_match('/(?<!\d)' . preg_quote($invoiceId, '/') . '(?!\d)/', $description)) {
            CE_Lib::log(4, "Quantum callback ignored: the invoice number does not correspond to the one in the transaction");
            $cPlugin->ForwardUser(1);
            return;
        }

        if (!is_numeric($verifiedAmount) || !isset($_GET['amount']) || $verifiedAmount != $_GET['amount']) {
            CE_Lib::log(4, "Quantum callback ignored: the paid amount does not correspond to the one in the transaction");
            $cPlugin->ForwardUser(1);
            return;
        }

        $cPlugin->setTransactionID($transId);
        $cPlugin->setAmount($verifiedAmount);

        if (strcasecmp($status, 'APPROVED') === 0) {
            $cPlugin->setLast4($result['CreditCardNumber'][0]['#'] ?? 'NA');
            $cPlugin->PaymentAccepted($verifiedAmount, "Quantum Gateway payment of {$verifiedAmount} was accepted.", $transId);
        } else {
            $cPlugin->PaymentRejected("Quantum Gateway payment of {$verifiedAmount} was rejected.");
        }
        $cPlugin->ForwardUser(1);
    }
}

?>
