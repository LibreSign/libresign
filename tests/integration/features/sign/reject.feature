Feature: sign-signature-rejection
  Scenario: Rejection is refused while the policy is disabled
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | false |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                 |
      | (jq).ocs.data.message | Signature rejection is not enabled for this document. |

  Scenario: The policy default applies to a request that says nothing about rejection
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: A requester keeps rejection off their own document
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":false}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                 |
      | (jq).ocs.data.message | Signature rejection is not enabled for this document. |

  Scenario: The policy default applies to an envelope that says nothing about rejection
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: Requester cannot enable rejection where a policy keeps it disabled
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "put" to ocs "/apps/libresign/api/v1/policies/user/admin/rejection_enabled"
      | value | false |
      | allowChildOverride | false |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                                              |
      | (jq).ocs.data.message | Signature rejection is disabled by policy and cannot be enabled for this document. |

  Scenario: Requester cannot change a setting the administrator enforces
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | false |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_behavior":"cancel"}} |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                                                 |
      | (jq).ocs.data.message | The rejection setting rejection_behavior cannot be used on this document: it is defined by global. |

  Scenario: The rejection comment cannot reach further than the rejection itself
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_visibility"
      | value | participants |
      | allowChildOverride | true |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_comment_visibility":"public"} |
      | allowChildOverride | {"rejection_comment_visibility":true} |
    Then the response should have a status code 400
    And the response should be a JSON array with the following mandatory values
      | key                 | value                                                                             |
      | (jq).ocs.data.error | The rejection comment cannot be visible to a wider audience than the rejection itself. |
    When sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_comment_visibility":"public"}} |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                                             |
      | (jq).ocs.data.message | The rejection comment cannot be visible to a wider audience than the rejection itself. |

  Scenario: Both rejection audiences are widened in one write, whatever the order of the values
    Given as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_comment_visibility":"public","rejection_visibility":"public"} |
      | allowChildOverride | {"rejection_comment_visibility":true,"rejection_visibility":true} |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                                | value  |
      | (jq).ocs.data.policies.rejection_visibility.effectiveValue         | public |
      | (jq).ocs.data.policies.rejection_comment_visibility.effectiveValue | public |
    When sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_visibility":"requester","rejection_comment_visibility":"requester"} |
      | allowChildOverride | {"rejection_visibility":true,"rejection_comment_visibility":true} |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                                | value     |
      | (jq).ocs.data.policies.rejection_visibility.effectiveValue         | requester |
      | (jq).ocs.data.policies.rejection_comment_visibility.effectiveValue | requester |
    When sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_visibility":"public","rejection_comment_visibility":"public"} |
      | allowChildOverride | {"rejection_visibility":true,"rejection_comment_visibility":true} |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                                | value  |
      | (jq).ocs.data.policies.rejection_visibility.effectiveValue         | public |
      | (jq).ocs.data.policies.rejection_comment_visibility.effectiveValue | public |

  Scenario: Requester offers rejection and the signer rejects with an optional comment
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | I am not the right person to sign this |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.status           | 3     |
      | (jq).ocs.data.workflowCanceled | false |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                | value                                  |
      | (jq).ocs.data.data[0].status                                                        | 1                                      |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.comment        | I am not the right person to sign this |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.commentPrivate | false                                  |

  Scenario: Rejection comment is required when the policy demands it
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | required |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                   |
      | (jq).ocs.data.message | A comment is required to reject this signature request. |
    When sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | I do not agree with the contract |
    Then the response should have a status code 200

  Scenario: The value stored with the request survives a later policy change
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | false |
      | allowChildOverride | true |
    Then the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | The policy changed after I was invited |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: A draft that opted out of rejection keeps it disabled through unrelated updates
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":false}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | name | renamed document |
    Then the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
    Then the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                 |
      | (jq).ocs.data.message | Signature rejection is not enabled for this document. |

  Scenario: A draft that offered rejection keeps it enabled through unrelated updates
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | name | renamed document |
    Then the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
    Then the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | Still offered after the updates |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: Requester changes the rejection setting while the request is a draft
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | status | 0 |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | policy | {"overrides":{"rejection_enabled":true}} |
    Then the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
    Then the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | Enabled while the request was still a draft |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: The stored value cannot change after the signing flow started
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | policy | {"overrides":{"rejection_enabled":true}} |
    Then the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | policy | {"overrides":{"rejection_enabled":false}} |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                                             |
      | (jq).ocs.data.message | The signature rejection settings cannot be changed after the signing flow has started. |
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | The stored value is still the one the request was created with |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: An envelope keeps the value it was created with after a later policy change
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | false |
      | allowChildOverride | true |
    Then the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | The envelope still offers rejection |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: An envelope draft that offered rejection keeps it enabled through unrelated updates
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | name | renamed package |
    Then the response should have a status code 200
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | The envelope still offers rejection |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: An envelope draft that opted out of rejection keeps it disabled through unrelated updates
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":false}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | name | renamed package |
    Then the response should have a status code 200
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                 |
      | (jq).ocs.data.message | Signature rejection is not enabled for this document. |

  Scenario: Requester changes the rejection setting while the envelope is a draft
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | policy | {"overrides":{"rejection_enabled":true}} |
    Then the response should have a status code 200
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | The envelope still offers rejection |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: The stored value of an envelope cannot change after the signing flow started
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | policy | {"overrides":{"rejection_enabled":true}} |
    Then the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | policy | {"overrides":{"rejection_enabled":false}} |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                                                 |
      | (jq).ocs.data.message | The signature rejection settings cannot be changed after the signing flow has started. |
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | The envelope still offers rejection |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: A comment the signer marked as private stays between them and the requester
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_visibility"
      | value | public |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_visibility"
      | value | public |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | I am in litigation with the other party |
      | privateComment | true |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                       | value                                   |
      | (jq).ocs.data.data[0].signers[] \| select(.me == true) \| .rejection.comment        | I am in litigation with the other party |
      | (jq).ocs.data.data[0].signers[] \| select(.me == true) \| .rejection.commentPrivate | true                                    |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                        | value                                   |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.comment        | I am in litigation with the other party |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.commentPrivate | true                                    |
    When as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                                 | value |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.rejectedAt != null     | true  |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.comment != null        | false |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.commentPrivate != null | false |

  Scenario: A comment left public is disclosed to the other signers
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_visibility"
      | value | public |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_visibility"
      | value | public |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | This document is not for me |
    Then the response should have a status code 200
    When as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                        | value                       |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.comment        | This document is not for me |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.commentPrivate | false                       |

  Scenario: Signer rejects through the signer UUID endpoint
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>/reject"
      | comment | Rejected from the signing link |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  Scenario: Another identity cannot reject a signature request through the signer UUID
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGN_REQUEST_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When as user "signer2"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGN_REQUEST_UUID>/reject"
      | comment | Not my signature request |
    Then the response should have a status code 422
    When as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                        | value |
      | (jq).ocs.data.data[0].signers[] \| select(.me == true) \| .status | 1     |

  Scenario: Rejection closes the workflow and blocks the actions that are no longer valid
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | cancel |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And fetch field "(SIGN_REQUEST_ID)ocs.data.data.0.signers.1.signRequestId" from previous JSON response
    And as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGNER2_UUID)ocs.data.data.0.signers.1.sign_request_uuid" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | true  |
    When sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                    |
      | (jq).ocs.data.message | The signing workflow of this document is already closed. |
    When as user "signer2"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGNER2_UUID>"
      | method | clickToSign |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                             | value                                                    |
      | (jq).ocs.data.errors[0].message | The signing workflow of this document is already closed. |
    When as user "admin"
    And sending "post" to ocs "/apps/libresign/api/v1/notify/signer"
      | fileId | <FILE_ID> |
      | signRequestId | <SIGN_REQUEST_ID> |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                    |
      | (jq).ocs.data.message | The signing workflow of this document is already closed. |
    When sending "delete" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/<SIGN_REQUEST_ID>"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                    |
      | (jq).ocs.data.message | The signing workflow of this document is already closed. |
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                    |
      | (jq).ocs.data.message | The signing workflow of this document is already closed. |
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                          | value |
      | (jq).ocs.data.data[0].status | 6     |

  Scenario: A rejection that does not cancel the workflow lets the others finish it
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:install --use-local-cert --java" with result code 0
    And run the command "libresign:install --use-local-cert --jsignpdf" with result code 0
    And run the command "libresign:install --use-local-cert --pdftk" with result code 0
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"factors":[{"name":"account","enabled":true,"requirement":"required","signatureMethods":{"clickToSign":{"enabled":true}},"signatureMethodEnabled":"clickToSign"}]} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGNER1_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    And as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGNER2_UUID)ocs.data.data.0.signers.1.sign_request_uuid" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | false |
    And sending "get" to ocs "/apps/libresign/api/v1/file/list"
    And the response should be a JSON array with the following mandatory values
      | key                           | value |
      | (jq).ocs.data.data[0].canSign | false |
    When as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list"
    Then the response should be a JSON array with the following mandatory values
      | key                           | value |
      | (jq).ocs.data.data[0].canSign | true  |
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGNER1_UUID>"
      | method | clickToSign |
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                             | value                                             |
      | (jq).ocs.data.errors[0].message | You rejected this document, so you cannot sign it. |
    When as user "signer2"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGNER2_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                    | value |
      | (jq).ocs.data.data[0].status           | 3     |
      | (jq).ocs.data.data[0].signers[0].status | 3    |
      | (jq).ocs.data.data[0].signers[1].status | 2    |

  Scenario: A rejection that comes after the others signed completes the workflow
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:install --use-local-cert --java" with result code 0
    And run the command "libresign:install --use-local-cert --jsignpdf" with result code 0
    And run the command "libresign:install --use-local-cert --pdftk" with result code 0
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"factors":[{"name":"account","enabled":true,"requirement":"required","signatureMethods":{"clickToSign":{"enabled":true}},"signatureMethodEnabled":"clickToSign"}]} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGNER1_UUID)ocs.data.data.0.signers.0.sign_request_uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGNER1_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    When as user "signer2"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | false |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                     | value |
      | (jq).ocs.data.data[0].status            | 3     |
      | (jq).ocs.data.data[0].signers[0].status | 2     |
      | (jq).ocs.data.data[0].signers[1].status | 3     |

  Scenario: Every signer rejecting a workflow that continues cancels it
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And user "observer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/enable_observer_profile"
      | value | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]},{"participantRole":"observer","identifyMethods":[{"method":"account","value":"observer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | false |
    When as user "signer2"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | true  |
    And sending "get" to ocs "/apps/libresign/api/v1/file/list"
    And the response should be a JSON array with the following mandatory values
      | key                           | value |
      | (jq).ocs.data.data[0].canSign | false |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                      | value |
      | (jq).ocs.data.data[0].status                                                             | 6     |
      | (jq)[.ocs.data.data[0].signers[] \| select(.participantRole == "signer") \| .status]   | [3,3] |
      | (jq)[.ocs.data.data[0].signers[] \| select(.participantRole == "observer") \| .status] | [4]   |

  Scenario: A single signer rejecting a workflow that continues cancels it
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | true  |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                     | value |
      | (jq).ocs.data.data[0].status            | 6     |
      | (jq).ocs.data.data[0].signers[0].status | 3     |

  Scenario: Every signer of a sequential flow rejecting a workflow that continues cancels it
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/signature_flow"
      | value | ordered_numeric |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"base64":"<SMALL_VALID_PDF_BASE64>"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}],"signingOrder":1},{"identifyMethods":[{"method":"account","value":"signer2"}],"signingOrder":2}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | false |
    When as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list"
    Then the response should be a JSON array with the following mandatory values
      | key                           | value |
      | (jq).ocs.data.data[0].canSign | true  |
    When sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | true  |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                     | value |
      | (jq).ocs.data.data[0].status            | 6     |
      | (jq).ocs.data.data[0].signers[0].status | 3     |
      | (jq).ocs.data.data[0].signers[1].status | 3     |

  Scenario: Every signer rejecting an envelope that continues cancels the envelope and its documents
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | false |
    When as user "signer2"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | true  |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                              | value |
      | (jq).ocs.data.data[0].nodeType                   | envelope |
      | (jq).ocs.data.data[0].status                     | 6     |
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/file_id/<FILE_ID>?showVisibleElements=false&showMessages=false&showValidateFile=false"
    And the response should be a JSON array with the following mandatory values
      | key                               | value |
      | (jq)[.ocs.data.files[].status]    | [6,6] |

  Scenario: An envelope that continues after a rejection completes when the other signer signs
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:install --use-local-cert --java" with result code 0
    And run the command "libresign:install --use-local-cert --jsignpdf" with result code 0
    And run the command "libresign:install --use-local-cert --pdftk" with result code 0
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/identify_methods"
      | value | (string){"factors":[{"name":"account","enabled":true,"requirement":"required","signatureMethods":{"clickToSign":{"enabled":true}},"signatureMethodEnabled":"clickToSign"}]} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | continue |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    When as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(SIGNER2_UUID)ocs.data.data.0.signers.1.sign_request_uuid" from previous JSON response
    And sending "post" to ocs "/apps/libresign/api/v1/sign/uuid/<SIGNER2_UUID>"
      | method | clickToSign |
    Then the response should have a status code 200
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                    | value    |
      | (jq).ocs.data.data[0].nodeType         | envelope |
      | (jq).ocs.data.data[0].status           | 3        |
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/file_id/<FILE_ID>?showVisibleElements=false&showMessages=false&showValidateFile=false"
    And the response should be a JSON array with the following mandatory values
      | key                               | value |
      | (jq)[.ocs.data.files[].status]    | [3,3] |

  Scenario: Rejecting one document of an envelope closes the whole envelope
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_behavior"
      | value | cancel |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    And sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    And the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | I do not agree with this package |
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                            | value |
      | (jq).ocs.data.workflowCanceled | true  |
    When sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422
    And the response should be a JSON array with the following mandatory values
      | key                   | value                                                    |
      | (jq).ocs.data.message | The signing workflow of this document is already closed. |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                                          | value                            |
      | (jq).ocs.data.data[0].nodeType                                               | envelope                         |
      | (jq).ocs.data.data[0].status                                                 | 6                                |
      | (jq).ocs.data.data[0].signers[] \| select(.status == 3) \| .rejection.comment | I do not agree with this package |

  Scenario: A draft is revalidated against the current administrator policy
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | true |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | document |
      | status | 0 |
      | policy | {"overrides":{"rejection_comment_mode":"required"}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_comment_mode"
      | value | optional |
      | allowChildOverride | false |
    Then the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | name | renamed document |
    Then the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | status | 1 |
    Then the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                  | value |
      | (jq).ocs.data.status | 3     |

  @api
  Scenario: An envelope draft is revalidated against the current administrator policy
    Given as user "admin"
    And user "signer1" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | false |
      | allowChildOverride | true |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | files | [{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc1.pdf"},{"base64":"<SMALL_VALID_PDF_BASE64>","name":"Doc2.pdf"}] |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | name | Package |
      | status | 0 |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And fetch field "(FILE_ID)ocs.data.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.uuid" from previous JSON response
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/rejection_enabled"
      | value | false |
      | allowChildOverride | false |
    And the response should have a status code 200
    When sending "patch" to ocs "/apps/libresign/api/v1/request-signature"
      | uuid | <FILE_UUID> |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]}] |
      | status | 1 |
    Then the response should have a status code 200
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 422

  Scenario: A private rejection status is redacted for every unsigned signer on every response
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And user "bystander" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/make_validation_url_private"
      | value | false |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_enabled":true,"rejection_behavior":"continue","rejection_comment_mode":"optional","rejection_visibility":"requester","rejection_comment_visibility":"requester"} |
      | allowChildOverride | {"rejection_enabled":true,"rejection_behavior":true,"rejection_comment_mode":true,"rejection_visibility":true,"rejection_comment_visibility":true} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | This document is not for me |
      | privateComment | false |
    Then the response should have a status code 200
    # The requester sees the real state and the rejection, on the list and on the validation page
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                                | value                       |
      | (jq).ocs.data.data[0].signers[] \| select(.displayStatus == "rejected") \| .status                  | 3                           |
      | (jq).ocs.data.data[0].signers[] \| select(.displayStatus == "rejected") \| .rejection.comment       | This document is not for me |
      | (jq).ocs.data.data[0].signers[] \| select(.displayStatus == "ready_to_sign") \| .status             | 1                           |
    When sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                                                    | value                       |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .status              | 3                           |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .statusText          | Rejected                    |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .rejection.comment   | This document is not for me |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "ready_to_sign") \| .status         | 1                           |
    # Nothing is hidden from the signer who rejected: their own entry and the pending signer keep the real state
    When as user "signer1"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                              | value                       |
      | (jq).ocs.data.signers[] \| select(.me == true) \| .displayStatus                  | rejected                    |
      | (jq).ocs.data.signers[] \| select(.me == true) \| .rejection.comment              | This document is not for me |
      | (jq).ocs.data.signers[] \| select(.me == false) \| .displayStatus                 | ready_to_sign               |
    # The other signer: every unsigned signer is redacted, their own pending entry included, so they
    # cannot find who rejected by comparing the entries
    When as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                     | value      |
      | (jq).ocs.data.signers[] \| select(.me == false) \| .displayStatus                        | not_signed |
      | (jq).ocs.data.signers[] \| select(.me == false) \| .statusText                           | Not signed |
      | (jq).ocs.data.signers[] \| select(.me == false) \| has("status")                         | false      |
      | (jq).ocs.data.signers[] \| select(.me == false) \| has("rejection")                      | false      |
      | (jq).ocs.data.signers[] \| select(.me == true) \| .displayStatus                         | not_signed |
      | (jq).ocs.data.signers[] \| select(.me == true) \| has("status")                          | false      |
      | (jq)[.ocs.data.signers[] \| select(.displayStatus != "not_signed")] \| length            | 0          |
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                              | value      |
      | (jq).ocs.data.data[0].signers[] \| select(.me == false) \| .displayStatus                         | not_signed |
      | (jq).ocs.data.data[0].signers[] \| select(.me == false) \| has("status")                          | false      |
      | (jq).ocs.data.data[0].signers[] \| select(.me == true) \| .displayStatus                          | not_signed |
      | (jq)[.ocs.data.data[0].signers[] \| select(.displayStatus != "not_signed")] \| length            | 0          |
      | (jq)[.ocs.data.data[0].files[0].signers[] \| select(.displayStatus != "not_signed")] \| length   | 0          |
    # An authenticated bystander and an anonymous reader cannot tell who rejected: both unsigned signers look the same
    When as user "bystander"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                            | value                     |
      | (jq)[.ocs.data.signers[].displayStatus] \| unique                               | ["not_signed"]            |
      | (jq)[.ocs.data.signers[] \| has("status")] \| unique                            | [false]                   |
      | (jq)[.ocs.data.signers[] \| has("rejection")] \| unique                         | [false]                   |
      | (jq)[.ocs.data.signers[].statusText] \| unique                                  | ["Not signed"]            |
    When as user ""
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                                            | value                     |
      | (jq)[.ocs.data.signers[].displayStatus] \| unique                               | ["not_signed"]            |
      | (jq)[.ocs.data.signers[] \| has("status")] \| unique                            | [false]                   |
      | (jq)[.ocs.data.signers[] \| has("rejection")] \| unique                         | [false]                   |
    # Redaction is only presentation: the rejected signer still cannot sign and the requester still sees the real state
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | again |
    Then the response should have a status code 422
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                        | value |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .status  | 3     |

  Scenario: A public rejection status is presented as rejected to everybody, with the comment only where the policy allows
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/make_validation_url_private"
      | value | false |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_enabled":true,"rejection_behavior":"continue","rejection_comment_mode":"optional","rejection_visibility":"public","rejection_comment_visibility":"requester"} |
      | allowChildOverride | {"rejection_enabled":true,"rejection_behavior":true,"rejection_comment_mode":true,"rejection_visibility":true,"rejection_comment_visibility":true} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | Public reason |
      | privateComment | false |
    Then the response should have a status code 200
    When as user ""
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                                                          | value         |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .status                    | 3             |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .statusText                | Rejected      |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .rejection.rejectedAt != null | true       |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .rejection \| has("comment")   | false      |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "ready_to_sign") \| .status               | 1             |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                       | value         |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .rejection.comment      | Public reason |

  Scenario: A canceled workflow stays visible while a private rejection does not tell who rejected
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/make_validation_url_private"
      | value | false |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_enabled":true,"rejection_behavior":"cancel","rejection_comment_mode":"optional","rejection_visibility":"requester","rejection_comment_visibility":"requester"} |
      | allowChildOverride | {"rejection_enabled":true,"rejection_behavior":true,"rejection_comment_mode":true,"rejection_visibility":true,"rejection_comment_visibility":true} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
    Then the response should have a status code 200
    When as user ""
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                       | value          |
      | (jq).ocs.data.status                                       | 6              |
      | (jq)[.ocs.data.signers[].displayStatus] \| unique          | ["not_signed"] |
      | (jq)[.ocs.data.signers[] \| has("status")] \| unique       | [false]        |
      | (jq)[.ocs.data.signers[] \| has("rejection")] \| unique    | [false]        |
    When as user "admin"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                           | value |
      | (jq).ocs.data.status                                                           | 6     |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "rejected") \| .status     | 3     |
      | (jq).ocs.data.signers[] \| select(.displayStatus == "ready_to_sign") \| .status | 1    |

  Scenario: A rejection shared with the participants reaches the other signer but not the public
    Given as user "admin"
    And user "signer1" exists
    And user "signer2" exists
    And user "bystander" exists
    And run the command "libresign:configure:openssl --cn test" with result code 0
    And sending "post" to ocs "/apps/libresign/api/v1/policies/system/make_validation_url_private"
      | value | false |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/policies/compound/system/rejection_enabled"
      | values | {"rejection_enabled":true,"rejection_behavior":"continue","rejection_comment_mode":"optional","rejection_visibility":"participants","rejection_comment_visibility":"participants"} |
      | allowChildOverride | {"rejection_enabled":true,"rejection_behavior":true,"rejection_comment_mode":true,"rejection_visibility":true,"rejection_comment_visibility":true} |
    And the response should have a status code 200
    And sending "post" to ocs "/apps/libresign/api/v1/request-signature"
      | file | {"url":"<BASE_URL>/apps/libresign/develop/pdf"} |
      | signers | [{"identifyMethods":[{"method":"account","value":"signer1"}]},{"identifyMethods":[{"method":"account","value":"signer2"}]}] |
      | name | document |
      | policy | {"overrides":{"rejection_enabled":true}} |
    And the response should have a status code 200
    And sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    And fetch field "(FILE_ID)ocs.data.data.0.id" from previous JSON response
    And fetch field "(FILE_UUID)ocs.data.data.0.uuid" from previous JSON response
    When as user "signer1"
    And sending "post" to ocs "/apps/libresign/api/v1/sign/file_id/<FILE_ID>/reject"
      | comment | Shared with the signers |
      | privateComment | false |
    Then the response should have a status code 200
    # The other signer takes part in the workflow: the real states and the comment reach them
    When as user "signer2"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                  | value                   |
      | (jq).ocs.data.signers[] \| select(.me == false) \| .displayStatus                     | rejected                |
      | (jq).ocs.data.signers[] \| select(.me == false) \| .status                            | 3                       |
      | (jq).ocs.data.signers[] \| select(.me == false) \| .rejection.comment                 | Shared with the signers |
      | (jq).ocs.data.signers[] \| select(.me == true) \| .displayStatus                      | ready_to_sign           |
    When sending "get" to ocs "/apps/libresign/api/v1/file/list?details=1"
    Then the response should be a JSON array with the following mandatory values
      | key                                                                                  | value                   |
      | (jq).ocs.data.data[0].signers[] \| select(.me == false) \| .displayStatus             | rejected                |
      | (jq).ocs.data.data[0].signers[] \| select(.me == false) \| .rejection.comment         | Shared with the signers |
    # Outside the workflow the rejection stays hidden: every unsigned signer looks the same
    When as user "bystander"
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should be a JSON array with the following mandatory values
      | key                                                       | value          |
      | (jq)[.ocs.data.signers[].displayStatus] \| unique          | ["not_signed"] |
      | (jq)[.ocs.data.signers[] \| has("status")] \| unique       | [false]        |
      | (jq)[.ocs.data.signers[] \| has("rejection")] \| unique    | [false]        |
    When as user ""
    And sending "get" to ocs "/apps/libresign/api/v1/file/validate/uuid/<FILE_UUID>"
    Then the response should have a status code 200
    And the response should be a JSON array with the following mandatory values
      | key                                                       | value          |
      | (jq)[.ocs.data.signers[].displayStatus] \| unique          | ["not_signed"] |
      | (jq)[.ocs.data.signers[] \| has("status")] \| unique       | [false]        |
      | (jq)[.ocs.data.signers[] \| has("rejection")] \| unique    | [false]        |
