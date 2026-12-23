<?php
return [
    // Public STUN discovers network addresses; media is not sent through STUN.
    // Replace with a company-managed STUN/TURN host if required by privacy policy.
    'stun'=>env('CRM_CALL_STUN','stun:stun.l.google.com:19302'),
    'turn'=>env('CRM_CALL_TURN'),
    'turn_secret'=>env('CRM_CALL_TURN_SECRET'),
];
