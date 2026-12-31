<?php

declare(strict_types=1);

/**
 * KSF FrontAccounting Module Hooks — ksf_FA_Contact
 *
 * Contact is the owning module for contact/person resolution. It answers the
 * RELATED_TO_FIELDS hook for the 'contact' type and provides ContactResolvedDto
 * instances built from native FA crm_persons/crm_contacts data.
 *
 * Contact resolution defaults: show First + Last name, optionally suffixed with
 * the contact-relation index in parentheses. Consuming modules may override
 * labels/fields via RELATED_TO_FIELDS or by injecting a custom resolver.
 *
 * CSR Association: allows a CSR to associate a contact to additional
 * customers/branches via the native add_crm_contact() function, with RBAC
 * and ksf_FA_Logging integration.
 *
 * @package KsfFA_ksf_FA_Contact
 * @version 1.0.0
 */

// ComposerDependencies: per-module copy of the template with MODULENAME
// replaced in the namespace. Required at the top of hooks.php to break the
// chicken-and-egg loop (vendor/ doesn't exist until composer runs).
require_once __DIR__ . '/ComposerDependencies.php';

\ksfraser\FrontAccounting\Common\Utils\ComposerDependencies::ensure(__DIR__);

$autoload_path = dirname(__FILE__) . '/vendor/autoload.php';
if (file_exists($autoload_path)) {
    require_once $autoload_path;
}

require_once __DIR__ . '/includes/common.inc';
require_once __DIR__ . '/includes/events.inc';

// Native FA contact functions for CSR association feature (only inside FA runtime)
if (!empty($path_to_root) && is_file($path_to_root . '/includes/db/crm_contacts_db.inc')) {
    require_once $path_to_root . '/includes/db/crm_contacts_db.inc';
}

use Ksfraser\FrontAccounting\Contact\Service\ContactService;
use ksfraser\RelatedTo\DTO\RelatedRecordDto;
use ksfraser\FrontAccounting\Common\Traits\WorkflowHooksTrait;

define('SS_ksf_FA_Contact', 152 << 8);

if (!defined('SA_CONTACT_VIEW')) {
    define('SA_CONTACT_VIEW', SS_ksf_FA_Contact | 1);
    define('SA_CONTACT_MANAGE', SS_ksf_FA_Contact | 2);
    define('SA_CONTACT_ADMIN', SS_ksf_FA_Contact | 3);
}

/**
 * Contact module hooks — owns the 'contact' type in RelatedTo, answers
 * RELATED_TO_FIELDS, CONTACT_RESOLVE and CONTACT_FIELDS.
 *
 * Also provides CSR contact-to-customer/branch association via native
 * add_crm_contact(), with RBAC and ksf_FA_Logging integration.
 *
 * @package KsfFA_ksf_FA_Contact
 * @version 1.0.0
 * @BABOK Related: BR-CT-001
 */
class hooks_ksf_FA_Contact extends hooks {
    use WorkflowHooksTrait;

    /**
     * The hook names this module answers to.
     */
    const RESPONDERS = array('RELATED_TO_FIELDS', 'CONTACT_RESOLVE', 'CONTACT_FIELDS', 'crm_register_tabs', 'authorize', 'associate_contact', 'contact_before_save', 'contact_after_save', 'contact_before_delete', 'contact_after_delete');

    var $module_name = 'ksf_FA_Contact';
    var $version = '1.0.0';

    /**
     * @BABOK Related: BR-CT-001
     */
    function install_tabs($app) {
        // Contact is reached via hooks from other modules; no dedicated app tab.
    }

    /**
     * @BABOK Related: BR-CT-001
     */
    function install_options($app) {
    }

    /**
     * @BABOK Related: BR-CT-001
     */
    function install_access() {
        $security_sections[SS_ksf_FA_Contact] = _("Contact Management");
        $security_areas['SA_CONTACT_VIEW'] = array(SA_CONTACT_VIEW, _("View contacts"));
        $security_areas['SA_CONTACT_MANAGE'] = array(SA_CONTACT_MANAGE, _("Manage contacts"));
        $security_areas['SA_CONTACT_ADMIN'] = array(SA_CONTACT_ADMIN, _("Administer contact associations"));

        return array($security_areas, $security_sections);
    }

    /**
     * @BABOK Related: BR-CT-001
     */
    function activate_extension($company, $check_only = true) {
        if ($check_only) {
            return true;
        }

        \ksfraser\FrontAccounting\Common\Utils\ComposerDependencies::ensure(__DIR__);

        $this->update_databases($company, array(
            '0_ksf_contact_profiles.sql' => array('ksf_contact_profiles'),
        ), false);

        $this->registerWorkflowType('contact', 'ksf_fa_contact');

        return true;
    }

    private function ensure_composer_dependencies() {
        \ksfraser\FrontAccounting\Common\Utils\ComposerDependencies::ensure(__DIR__);
    }

    // ------------------------------------------------------------------
    // Inter-module discovery contract
    // ------------------------------------------------------------------

    /**
     * @BABOK Related: BR-CT-001
     */
    public function getModuleConstants(&$data, $opts = null) {
        $data['constants'] = array(
            'SS_ksf_FA_Contact' => SS_ksf_FA_Contact,
            'SA_CONTACT_VIEW' => SA_CONTACT_VIEW,
            'SA_CONTACT_MANAGE' => SA_CONTACT_MANAGE,
            'SA_CONTACT_ADMIN' => SA_CONTACT_ADMIN,
        );
        return true;
    }

    /**
     * @BABOK Related: BR-CT-001
     */
    public function getModuleCapabilities(&$data, $opts = null) {
        $data['capabilities'] = self::RESPONDERS;
        return true;
    }

    /**
     * crm_register_tabs — registers the ksf_FA_Contact tab with CRM's app shell.
     *
     * @param array &$data Modified by reference; 'tabs' array is appended to.
     */
    public function crm_register_tabs(&$data)
    {
        if (!isset($data['tabs']) || !is_array($data['tabs'])) {
            $data['tabs'] = [];
        }
        $data['tabs'][] = [
            'key'             => 'contact',
            'label'           => _('Contacts'),
            'security'        => 'SA_CONTACT_VIEW',
            'controller_class'=> 'Ksfraser\\FrontAccounting\\Contact\\Controller\\ContactTabController',
            'page'            => 'pages/contacts.php',
            'fa_type'         => MENU_INQUIRY,
        ];
    }

    /**
     * @BABOK Related: BR-CT-001
     */
    public function hasCapability(&$data, $opts = null) {
        $capability = is_array($opts) && isset($opts['capability']) ? $opts['capability'] : null;
        if ($capability === null && isset($data['capability'])) {
            $capability = $data['capability'];
        }
        $data['has_capability'] = in_array($capability, self::RESPONDERS, true);
        return $data['has_capability'];
    }

    /**
     * @BABOK Related: BR-CT-001
     */
    public function respondToCapabilityRequest(&$data, $opts = null) {
        $request = is_array($opts) && isset($opts['request'])
            ? $opts['request']
            : (isset($data['request']) ? $data['request'] : 'capabilities');

        $data['request'] = $request;
        $data['module'] = $this->module_name;

        if (strpos($request, 'has:') === 0) {
            return $this->hasCapability($data, array('capability' => substr($request, 4)));
        }

        switch ($request) {
            case 'capabilities':
                return $this->getModuleCapabilities($data, $opts);
            case 'constants':
                return $this->getModuleConstants($data, $opts);
            default:
                $data['error'] = 'Unknown request type: ' . $request;
                return null;
        }
    }

    // ------------------------------------------------------------------
    // RBAC authorize responder
    // ------------------------------------------------------------------

    /**
     * RBAC authorize responder — called via hook_invoke_first('authorize', $data)
     * by ksf_FA_RBAC or by consuming modules directly.
     *
     * @param array &$data {
     *     @var int    $user_id       FA user ID
     *     @var string $action        'view' | 'edit' | 'delete' | 'create' | 'associate'
     *     @var string $module        Module name (e.g. 'contact')
     *     @var string $resource_type Resource type (e.g. 'contact')
     *     @var int    $resource_id   Optional record ID
     * }
     * @return bool|null True=allowed, False=denied, Null=no opinion
     */
    public function authorize(&$data, $opts = null) {
        if (!isset($data['module']) || $data['module'] !== 'contact') {
            return null;
        }
        if (!isset($data['action'])) {
            return null;
        }

        $userId = isset($data['user_id']) ? (int) $data['user_id'] : 0;
        $action = (string) $data['action'];
        $resId  = isset($data['resource_id']) ? (int) $data['resource_id'] : null;

        if ($userId <= 0) {
            return null;
        }

        $this->logRbacCheck($userId, $action, 'contact', $resId);

        // Create: require MANAGE access
        if ($action === 'create') {
            return $this->userHasArea('SA_CONTACT_MANAGE');
        }

        // Associate contact to customer/branch: CSR can associate, manager can delete
        if ($action === 'associate') {
            return $this->userHasArea('SA_CONTACT_MANAGE');
        }

        // For view/edit/delete on a specific record
        if ($resId !== null) {
            return $this->checkRecordAccess($userId, $action, $resId);
        }

        // List access: require VIEW access
        if ($action === 'view' || $action === 'list') {
            return $this->userHasArea('SA_CONTACT_VIEW');
        }

        // Edit access: require MANAGE
        if ($action === 'edit') {
            return $this->userHasArea('SA_CONTACT_MANAGE');
        }

        // Delete: admin only
        if ($action === 'delete') {
            return $this->userHasArea('SA_CONTACT_ADMIN');
        }

        return null;
    }

    /**
     * Check record-level access for contact records.
     */
    private function checkRecordAccess(int $userId, string $action, int $recordId) {
        global $db;

        if (!$db) {
            return null;
        }

        // Delete is always admin-only
        if ($action === 'delete') {
            return $this->userHasArea('SA_CONTACT_ADMIN');
        }

        // View/edit: require appropriate area
        if ($action === 'view') {
            return $this->userHasArea('SA_CONTACT_VIEW');
        }
        if ($action === 'edit') {
            return $this->userHasArea('SA_CONTACT_MANAGE');
        }

        return null;
    }

    /**
     * Check if user has a given security area.
     */
    private function userHasArea(string $area): bool {
        return function_exists('can_access') && can_access($area);
    }

    /**
     * Log an RBAC check via ksf_FA_Logging.
     */
    private function logRbacCheck(int $userId, string $action, string $module, ?int $recordId) {
        $payload = array(
            'module'   => $this->module_name,
            'level'    => 'info',
            'message'  => 'RBAC check: ' . $action . ' on ' . $module . ' for user ' . $userId,
            'context'  => array(
                'action'      => $action,
                'module'      => $module,
                'record_id'   => $recordId,
                'user_id'     => $userId,
            ),
            'user_id'  => $userId,
        );

        if (function_exists('hook_invoke_all')) {
            hook_invoke_all('ksf_log', $payload);
        }
    }

    // ------------------------------------------------------------------
    // Hook responders
    // ------------------------------------------------------------------

    /**
     * RELATED_TO_FIELDS — the owning module answers with the display fields
     * it wants shown for the 'contact' type.
     *
     * @param array $data Modified by reference
     * @param array|null $opts
     * @return null
     * @since 1.0.0
     * @BABOK Related: BR-CT-001
     */
    public function RELATED_TO_FIELDS(&$data, $opts = null) {
        if (!isset($data['module']) || !is_string($data['module'])) {
            $data['error'] = 'RELATED_TO_FIELDS requires data[module]';
            return null;
        }
        if (!isset($data['type']) || !is_string($data['type'])) {
            $data['error'] = 'RELATED_TO_FIELDS requires data[type]';
            return null;
        }
        if ($data['type'] !== 'contact') {
            return null;
        }
        if (!isset($data['fields']) || !is_array($data['fields'])) {
            $data['fields'] = array();
        }
        $data['fields'] = array_merge($data['fields'], array(
            'displayName' => _('Contact'),
            'firstName'   => _('First Name'),
            'lastName'    => _('Last Name'),
            'contactIndex'=> _('Index'),
        ));
        return null;
    }

    /**
     * CONTACT_RESOLVE — resolve one contact by person id, returning a
     * ContactResolvedDto.
     *
     * @param array $data Modified by reference
     * @param array|null $opts
     * @return null
     * @since 1.0.0
     * @BABOK Related: BR-CT-001
     */
    public function CONTACT_RESOLVE(&$data, $opts = null) {
        if (!isset($data['person_id']) || !is_numeric($data['person_id'])) {
            $data['error'] = 'CONTACT_RESOLVE requires data[person_id]';
            return null;
        }
        if (!isset($data['dto']) || !$data['dto'] instanceof RelatedRecordDto) {
            $data['error'] = 'CONTACT_RESOLVE requires data[dto] as RelatedRecordDto';
            return null;
        }

        $personId = (int) $data['person_id'];
        $dto = $data['dto'];

        hook_invoke_all('CONTACT_RESOLVE', $data);
        if (isset($data['result'])) {
            if ($data['result'] instanceof \ksfraser\RelatedTo\DTO\ContactResolvedDto) {
                return null;
            }
            if (is_array($data['result']) && count($data['result']) > 0) {
                $contact = $data['result'][0];
                $data['result'] = new \ksfraser\RelatedTo\DTO\ContactResolvedDto(
                    $dto,
                    $contact->getName(),
                    $contact->getName2(),
                    $contact->getContactId()
                );
                $data['result']->setUrl('/crm/crm_contacts.php?contact_id=' . (int) $contact->getId());
                return null;
            }
        }

        $service = new ContactService();
        $result = $service->resolveById($personId, $dto);
        $data['result'] = $result;
        return null;
    }

    /**
     * CONTACT_FIELDS — return the field map for the contact type.
     *
     * @param array $data Modified by reference
     * @param array|null $opts
     * @return null
     * @since 1.0.0
     * @BABOK Related: BR-CT-001
     */
    public function CONTACT_FIELDS(&$data, $opts = null) {
        $data['fields'] = array(
            'displayName' => _('Contact'),
            'firstName'   => _('First Name'),
            'lastName'    => _('Last Name'),
            'contactIndex'=> _('Index'),
        );
        return null;
    }

    // ------------------------------------------------------------------
    // CSR Association: associate contact to additional customers/branches
    // ------------------------------------------------------------------

    /**
     * associate_contact — associate a contact to an additional customer/branch.
     * Uses native FA add_crm_contact() function. CSR can associate; manager
     * can delete associations.
     *
     * @param array &$data {
     *     @var int    $person_id   Person id (crm_persons.id)
     *     @var string $type        Contact type (e.g. 'customer')
     *     @var string $action      Contact action (e.g. 'counter', 'phone')
     *     @var int    $entity_id   Entity id (debtor_no or branch id)
     *     @var int    $user_id     FA user id performing the association
     * }
     * @return null
     */
    public function associate_contact(&$data, $opts = null) {
        if (!isset($data['person_id']) || !is_numeric($data['person_id'])) {
            $data['error'] = 'associate_contact requires data[person_id]';
            return null;
        }
        if (!isset($data['type']) || !is_string($data['type'])) {
            $data['error'] = 'associate_contact requires data[type]';
            return null;
        }
        if (!isset($data['action']) || !is_string($data['action'])) {
            $data['error'] = 'associate_contact requires data[action]';
            return null;
        }
        if (!isset($data['entity_id'])) {
            $data['error'] = 'associate_contact requires data[entity_id]';
            return null;
        }
        $userId = isset($data['user_id']) ? (int) $data['user_id'] : 0;
        if ($userId <= 0) {
            $data['error'] = 'associate_contact requires data[user_id]';
            return null;
        }

        // RBAC: CSR can associate (MANAGE area)
        if (!$this->userHasArea('SA_CONTACT_MANAGE')) {
            $data['error'] = 'Insufficient permissions to associate contact';
            $this->logAssociation($data['person_id'], $data['entity_id'], 'denied', $userId);
            return null;
        }

        $personId = (int) $data['person_id'];
        $type = (string) $data['type'];
        $action = (string) $data['action'];
        $entityId = (int) $data['entity_id'];

        // Fire pre-save workflow hook
        $payload = $data;
        $this->fireWorkflowHook('contact', 'before_save', $payload);

        // Use native FA function to create the contact relation
        $result = add_crm_contact($type, $action, $entityId, $personId);

        if ($result === false) {
            $data['error'] = 'Failed to associate contact with entity';
            $this->logAssociation($personId, $entityId, 'failed', $userId);
            return null;
        }

        // Fire post-save workflow hook
        $resultData = array(
            'person_id' => $personId,
            'entity_id' => $entityId,
            'type' => $type,
            'action' => $action,
            'contact_id' => $result,
        );
        $this->fireWorkflowHook('contact', 'after_save', $resultData);

        // Log the association
        $this->logAssociation($personId, $entityId, 'associated', $userId);

        $data['contact_id'] = $result;
        $data['associated'] = true;

        return null;
    }

    // ------------------------------------------------------------------
    // Pre/post handler hooks
    // ------------------------------------------------------------------

    public function contact_before_save(&$data, $opts = null) {
        if (!isset($data['module']) || $data['module'] !== 'contact') {
            return null;
        }
        $payload = $data;
        $this->fireWorkflowHook('contact', 'before_save', $payload);
        $this->logContactAction('contact_before_save', $data);
        return null;
    }

    public function contact_after_save(&$data, $opts = null) {
        if (!isset($data['module']) || $data['module'] !== 'contact') {
            return null;
        }
        $payload = $data;
        $this->fireWorkflowHook('contact', 'after_save', $payload);
        $this->logContactAction('contact_after_save', $data);
        return null;
    }

    public function contact_before_delete(&$data, $opts = null) {
        if (!isset($data['module']) || $data['module'] !== 'contact') {
            return null;
        }
        $this->fireWorkflowHook('contact', 'before_delete', $data);
        $this->logContactAction('contact_before_delete', $data);
        return null;
    }

    public function contact_after_delete(&$data, $opts = null) {
        if (!isset($data['module']) || $data['module'] !== 'contact') {
            return null;
        }
        $this->fireWorkflowHook('contact', 'after_delete', $data);
        $this->logContactAction('contact_after_delete', $data);
        return null;
    }

    // ------------------------------------------------------------------
    // Logging helpers
    // ------------------------------------------------------------------

    private function logContactAction(string $action, array $data) {
        $payload = array(
            'module'   => $this->module_name,
            'level'    => 'info',
            'message'  => 'Contact action: ' . $action,
            'context'  => $data,
            'user_id'  => isset($data['user_id']) ? (int) $data['user_id'] : 0,
        );

        if (function_exists('hook_invoke_all')) {
            hook_invoke_all('ksf_log', $payload);
        }
    }

    private function logAssociation(int $personId, int $entityId, string $operation, int $userId) {
        $payload = array(
            'module'   => $this->module_name,
            'level'    => 'info',
            'message'  => 'Contact association ' . $operation . ': person_id=' . $personId . ' entity_id=' . $entityId,
            'context'  => array(
                'person_id'   => $personId,
                'entity_id'   => $entityId,
                'operation'   => $operation,
            ),
            'user_id'  => $userId,
        );

        if (function_exists('hook_invoke_all')) {
            hook_invoke_all('ksf_log', $payload);
        }
    }

    /**
     * Canonical FA URL for viewing one contact record.
     *
     * @param int $personId Person id (crm_persons.id)
     * @return string Web-root-relative URL
     * @since 1.0.0
     */
    private function contactUrl($personId) {
        return '/crm/crm_contacts.php?contact_id=' . (int) $personId;
    }
}
