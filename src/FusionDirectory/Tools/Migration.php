<?php
/*
  This code is part of FusionDirectory (https://www.fusiondirectory.org/)

  Copyright (C) 2020-2026 FusionDirectory

  This program is free software; you can redistribute it and/or modify
  it under the terms of the GNU General Public License as published by
  the Free Software Foundation; either version 2 of the License, or
  (at your option) any later version.

  This program is distributed in the hope that it will be useful,
  but WITHOUT ANY WARRANTY; without even the implied warranty of
  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
  GNU General Public License for more details.

  You should have received a copy of the GNU General Public License
  along with this program; if not, write to the Free Software
  Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA 02110-1301, USA.
*/

namespace FusionDirectory\Tools;

use FusionDirectory\Integrator\Ldap;
use FusionDirectory\Integrator\Cli;
use FusionDirectory\Integrator\Ldap\Exception;
use SodiumException;

/**
 * Tool to migrate data from one FusionDirectory version to the next, if need be
 */
class Migration extends Cli\LdapApplication
{
  public function __construct ()
  {
    parent::__construct();

    $this->options = array_merge(
      $this->getVarOptions(),
      [
        'migrate-interfaces' => [
          'help'    => 'Migrating your systems from FD < 1.4',
          'command' => 'cmdMigrateInterfaces',
        ],
        'remove-supann-root' => [
          'help'    => 'Remove SupAnn root establishment from FD < 1.4',
          'command' => 'cmdRemoveSupannRoot',
        ],
        'migrate-users'      => [
          'help'    => 'Migrating your users',
          'command' => 'cmdMigrateUsers',
        ],
        'migrate-supannobjects'      => [
          'help'    => 'Migrating your Supann Objects',
          'command' => 'cmdMigrateSupannObjects',
        ],
        'migrate-supannlists:'      => [
          'help'    => 'Migrating your Supann Lists to Supann Objects',
          'command' => 'cmdMigrateSupannLists',
        ],
        'migrate-supann-labels'  => [
          'help'    => 'Migrate supann label attributes to generic fdSupannLabel',
          'command' => 'cmdMigrateSupannLabelAttributes',
        ],
        'check-ids'          => [
          'help'    => 'Checking for duplicated uid or gid numbers',
          'command' => 'cmdCheckIds',
        ],
        'list-deprecated'    => [
          'help'    => 'List deprecated attributes and objectclasses',
          'command' => 'cmdListDeprecated',
        ],
        'check-deprecated'   => [
          'help'    => 'List LDAP entries using deprecated attributes or objectclasses',
          'command' => 'cmdCheckDeprecated',
        ],
        'ldif-deprecated'    => [
          'help'    => 'Print an LDIF removing deprecated attributes',
          'command' => 'cmdLdifDeprecated',
        ],
        'migrate-snapshot-base' => [
          'help'    => 'Migrate fdSnapshotBase from full DN to relative OU',
          'command' => 'cmdMigrateSnapshotBase',
        ],
      ],
      $this->options
    );
  }

  /**
   * Run the tool
   * @param array<string> $argv
   * @throws Exception|\Exception
   */
  public function run (array $argv): void
  {
    parent::run($argv);

    if (isset($this->getopt['set-var']) && !empty($this->getopt['set-var'])) {
      $this->cmdSetVar($this->getopt['set-var']);
      unset($this->getopt['set-var']);
    }

    if (isset($this->getopt['migrate-supannlists']) && !empty($this->getopt['migrate-supannlists'])) {
      $this->cmdMigrateSupannLists($this->getopt['migrate-supannlists']);
      unset($this->getopt['migrate-supannlists']);
    }

    $this->runCommands();
  }

  /**
   * Load locations information from FusionDirectory configuration file
   * @return array<array{tls: bool, uri: string, base: string, bind_dn: string, bind_pwd: string}> locations
   * @throws SodiumException
   */
  protected function loadFusionDirectoryConfigurationFile (): array
  {
    $this->configFilePath  = $this->vars['fd_config_dir'] . '/' . $this->vars['config_file'];
    $this->secretsFilePath = $this->vars['fd_config_dir'] . '/' . $this->vars['secrets_file'];

    return parent::loadFusionDirectoryConfigurationFile();
  }

  /* Helpers */

  /**
   * Check if there are no duplicated values of $attribute for objects with class objectClass
   * @throws Exception
   */
  protected function checkIdNumbers (string $objectClass, string $attribute, string $type): void
  {
    if ($this->verbose()) {
      printf('Searching for several objects with objectClass %s using the same value of %s' . "\n", $objectClass, $attribute);
    }
    $list = $this->ldap->search(
      $this->base,
      "(&(objectClass=$objectClass)($attribute=*))",
      [$attribute]
    );
    $list->assert();

    $tmp = [];

    foreach ($list as $dn => $entry) {
      if (!isset($tmp[$entry[$attribute][0]])) {
        $tmp[$entry[$attribute][0]] = [];
      }
      $tmp[$entry[$attribute][0]][] = $dn;
    }
    $list->assertIterationWentFine();

    $dups = 0;
    foreach ($tmp as $id => $dns) {
      if (count($dns) > 1) {
        $dups = 1;
        echo "The following $type use the same $attribute $id:\n";
        foreach ($dns as $dn) {
          echo "\t$dn\n";
        }
      }
    }
    if ($dups == 0) {
      echo "There are no duplicated ${attribute}s\n";
    }
  }

  /**
   * Get LDAP attributes which have been deprecated
   * @return array{0: array<int,string>, 1: array<int,string>}
   * @throws Exception
   */
  protected function getDeprecated (): array
  {
    $dse  = $this->ldap->getDSE(['subschemaSubentry']);
    $list = $this->ldap->search(
      $dse['subschemaSubentry'][0],
      '(objectClass=*)',
      ['attributeTypes', 'objectClasses'],
      'base'
    );
    $list->assert();
    $attributes = [];
    $classes    = [];
    foreach ($list as $schema) {
      foreach ($schema['attributeTypes'] as $attributeType) {
        if (strpos($attributeType, 'OBSOLETE') !== FALSE) {
          $attributes[] = $attributeType;
        }
      }
      foreach ($schema['objectClasses'] as $objectClass) {
        if (strpos($objectClass, 'OBSOLETE') !== FALSE) {
          $classes[] = $objectClass;
        }
      }
      $list->assertIterationWentFine();
    }

    return [$attributes, $classes];
  }

  /* Commands */

  /**
   * Check for duplication uid or gid numbers in the LDAP tree
   * @throws Exception
   */
  protected function cmdCheckIds (): void
  {
    try {
      $this->readFusionDirectoryConfigurationFileAndConnectToLdap();
    } catch (Exception | SodiumException $e) {
      echo $e->getMessage();
    }

    $this->checkIdNumbers('posixAccount', 'uidNumber', 'users');

    $this->checkIdNumbers('posixGroup', 'gidNumber', 'groups');
  }

  /**
   * List deprecated attributes and classes from schemas
   * @throws Exception
   * @throws SodiumException
   */
  protected function cmdListDeprecated (): void
  {
    $this->readFusionDirectoryConfigurationFileAndConnectToLdap();

    [$attributes, $objectclasses] = $this->getDeprecated();

    echo "Deprecated attributes:\n";
    foreach ($attributes as $attribute) {
      $at = Ldap\Schema::parseDefinition($attribute);
      printf(" %-30s\t%-60s\t- %s\n",
        ($at['NAME'] ?? ''),
             '(' . ($at['DESC'] ?? '') . ')', $at['OID']
      );
    }

    echo "\nDeprecated objectClasses:\n";
    foreach ($objectclasses as $objectclass) {
      $oc = Ldap\Schema::parseDefinition($objectclass);
      printf(" %-30s\t%-60s\t- %s\n",
        ($oc['NAME'] ?? ''),
             '(' . ($oc['DESC'] ?? '') . ')', $oc['OID']
      );
    }
  }

  /**
   * Check if there are entries using deprecated attributes or classes in the LDAP tree
   * @throws Exception
   * @throws SodiumException
   */
  protected function cmdCheckDeprecated (): void
  {
    $this->readFusionDirectoryConfigurationFileAndConnectToLdap();

    list($attributes, $objectclasses) = $this->getDeprecated();

    $filterAttrs = '(|' . implode('', array_map(
        function ($attribute) {
          $at = Ldap\Schema::parseDefinition($attribute);
          return '(' . $at['NAME'] . '=*)';
        },
        $attributes
      )) . ')';

    $list = $this->ldap->search($this->base, $filterAttrs, ['dn']);
    $list->assert();

    if ($list->count() > 0) {
      foreach ($list as $dn => $entry) {
        echo $dn . " contains an obsolete attribute\n";
      }
      $list->assertIterationWentFine();
    } else {
      echo "There are no entries in the LDAP using obsolete attributes\n";
    }

    $useobsoletes = 0;
    foreach ($objectclasses as $objectclass) {
      $oc   = Ldap\Schema::parseDefinition($objectclass);
      $list = $this->ldap->search(
        $this->base,
        '(objectClass=' . $oc['NAME'] . ')',
        ['dn']
      );
      $list->assert();

      if ($list->count() > 0) {
        $useobsoletes = 1;
        foreach ($list as $dn => $entry) {
          echo $dn . " uses the obsolete object class " . $oc['NAME'] . "\n";
        }
        $list->assertIterationWentFine();
      }
    }

    if (!$useobsoletes) {
      echo "There are no entries in the LDAP using obsolete classes\n";
    }
  }

  /**
   * Remove SupAnn root information from FD<1.4
   * @throws Exception
   * @throws SodiumException
   */
  protected function cmdRemoveSupannRoot (): void
  {
    $this->readFusionDirectoryConfigurationFileAndConnectToLdap();

    $list = $this->ldap->search($this->base, '(&(objectClass=supannOrg)(objectClass=eduOrg))', ['dn'], 'one');
    $list->assert();

    if ($list->count() > 0) {
      echo 'There is an outdated SupAnn establishement stored under root node:' . "\n";

      foreach ($list as $dn => $entry) {
        echo $dn . "\n";
      }

      echo 'You should remove this entry and check the "Root establishment" checkbox' . "\n";
      echo ' in FusionDirectory to save it in the root node instead.' . "\n";

      if ($this->askYnQuestion('Remove this entry?')) {
        foreach ($list as $dn => $entry) {
          try {
            $result = $this->ldap->delete($dn);
            $result->assert();
            echo 'Deleted entry "' . $dn . '"' . "\n";
          } catch (Exception $e) {
            echo 'Failed to delete entry "' . $dn . '": ' . $e->getMessage() . "\n";
          }
        }
      }
    } else {
      echo 'There is no outdated SupAnn establishement stored under root node.' . "\n";
    }
  }

  /**
   * Add object classes to people branch users
   * @throws Exception
   */
  protected function cmdMigrateUsers (): void
  {
    try {
      $this->readFusionDirectoryConfigurationFileAndConnectToLdap();
    } catch (Exception | SodiumException $e) {
    }

    if ($this->verbose()) {
      printf('Searching for user objects missing objectClass inetOrgPerson' . "\n");
    }
    $list = $this->ldap->search(
      $this->base,
      '(&' .
      '(|' .
      '(objectClass=posixAccount)' .
      '(objectClass=person)' .
      '(objectClass=OpenLDAPperson)' .
      ')' .
      '(!(objectClass=ipHost))' .
      '(!(objectClass=inetOrgPerson))' .
      '(uid=*)' .
      ')',
      ['objectClass']
    );
    $list->assert();

    if ($list->count() > 0) {
      echo 'The following users are missing objectClasses:' . "\n";

      foreach ($list as $dn => $entry) {
        echo $dn . "\n";
      }

      if ($this->askYnQuestion('Add the inetOrgPerson objectClass to all these entries?')) {
        foreach ($list as $dn => $entry) {
          try {
            $result = $this->ldap->mod_add($dn, ['objectClass' => array_values(array_diff(['person', 'organizationalPerson', 'inetOrgPerson'], $entry['objectClass']))]);
            $result->assert();
          } catch (Exception $e) {
            echo 'Failed to modify entry "' . $dn . '": ' . $e->getMessage() . "\n";
          }
        }
      }
    }
  }

  /**
   * Migrate SupannObjects
   * @throws Exception
   */
  protected function cmdMigrateSupannObjects (): void
  {
    try {
      $this->readFusionDirectoryConfigurationFileAndConnectToLdap();
    } catch (Exception | SodiumException $e) {
    }

    if ($this->verbose()) {
      printf('Searching for SupannObjects to be migrate' . "\n");
    }

    try {
      $list = $this->ldap->search(
        'cn=config,ou=fusiondirectory,' . $this->base,
        '(&' .
        '(|' .
        '(fdSupannRessourceLabels=*)' .
        '(fdSupannRessourceSubStates=*)' .
        '(fdSupannRessourceSubStatesLabels=*)' .
        '(fdSupannCiviliteValues=*)' .
        '(fdMainPopulationCodeConf=*)' .
        '(fdLocalPopulationCodeConf=*)' .
        '(fdSupannConsentementObjects=*)' .
        '(fdSupannConsentementTypes=*)' .
        ')' .
        ')',
        [
          'fdSupannRessourceLabels', 'fdSupannRessourceSubStates',
          'fdSupannRessourceSubStatesLabels', 'fdSupannCiviliteValues',
          'fdMainPopulationCodeConf', 'fdLocalPopulationCodeConf',
          'fdSupannConsentementObjects', 'fdSupannConsentementTypes',
          'fdSupannMailPriveTypes', 'fdSupannTelephonePriveTypes',
          'fdSupannAdressePostalePriveeTypes', 'fdSupannCMSTypes',
          'fdSupannCMSSources', 'fdSupannCMSFormats', 'fdSupannCMSAppDomains'
        ]
      );
      $list->assert();
      echo 'SupannObjects entries found in configuration' . "\n";

      try {
        $ou        = 'ou=supannobjects';
        $ouName    = 'supannobjects';
        echo 'Create ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=ressources,ou=supannobjects';
        $ouName    = 'ressources';
        echo 'Create ou=ressources,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=states,ou=supannobjects';
        $ouName    = 'states';
        echo 'Create ou=states,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=substates,ou=supannobjects';
        $ouName    = 'substates';
        echo 'Create ou=substates,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=populationcodes,ou=supannobjects';
        $ouName    = 'populationcodes';
        echo 'Create ou=populationcodes,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=civilite,ou=supannobjects';
        $ouName    = 'civilite';
        echo 'Create ou=civilite,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=consent,ou=supannobjects';
        $ouName    = 'consent';
        echo 'Create ou=consent,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=prive,ou=supannobjects';
        $ouName    = 'prive';
        echo 'Create ou=prive,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=mail,ou=prive,ou=supannobjects';
        $ouName    = 'mail';
        echo 'Create ou=mail,ou=prive,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=telephone,ou=prive,ou=supannobjects';
        $ouName    = 'telephone';
        echo 'Create ou=telephone,ou=prive,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=adressePostale,ou=prive,ou=supannobjects';
        $ouName    = 'adressePostale';
        echo 'Create ou=adressePostale,ou=prive,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      try {
        $ou        = 'ou=cms,ou=supannobjects';
        $ouName    = 'cms';
        echo 'Create ou=cms,ou=supannobjects branch' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      // Track processed population codes to avoid duplicates between defaults and config
      $processedPopulationCodes = [];

      // Add default population codes (from old setBasicMainCodes())
      $defaultPopulationCodes = [
        '{SUPANN}PX' => [
          'label' => 'Enseignant externe',
          'eduPersonAffiliation' => ['affiliate', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'affiliate',
          'weight' => 200
        ],
        '{SUPANN}PXL' => [
          'label' => 'Lecteur de bibliothèque',
          'eduPersonAffiliation' => ['registered-reader'],
          'eduPersonPrimaryAffiliation' => 'registered-reader',
          'weight' => 190
        ],
        '{SUPANN}PXR' => [
          'label' => 'Retraité',
          'eduPersonAffiliation' => ['retired'],
          'eduPersonPrimaryAffiliation' => 'retired',
          'weight' => 220
        ],
        '{SUPANN}PXSP' => [
          'label' => 'Prestataire externe',
          'eduPersonAffiliation' => ['affiliate'],
          'eduPersonPrimaryAffiliation' => 'affiliate',
          'weight' => 280
        ],
        '{SUPANN}PXU' => [
          'label' => 'Utilisateur hébergé',
          'eduPersonAffiliation' => ['affiliate'],
          'eduPersonPrimaryAffiliation' => 'affiliate',
          'weight' => 200
        ],
        '{SUPANN}RG' => [
          'label' => 'Personnel géré',
          'eduPersonAffiliation' => ['employee'],
          'eduPersonPrimaryAffiliation' => 'employee',
          'weight' => 0
        ],
        '{SUPANN}RGI' => [
          'label' => 'Personnel géré intérimaire',
          'eduPersonAffiliation' => ['employee', 'member'],
          'eduPersonPrimaryAffiliation' => 'member',
          'weight' => 700
        ],
        '{SUPANN}RGIE' => [
          'label' => 'Enseignant vacataire',
          'eduPersonAffiliation' => ['employee', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'teacher',
          'weight' => 700
        ],
        '{SUPANN}RGIS' => [
          'label' => 'Contractuel administratif saisonnier',
          'eduPersonAffiliation' => ['employee', 'member', 'staff'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 700
        ],
        '{SUPANN}RGN' => [
          'label' => 'Personnel géré non-permanent',
          'eduPersonAffiliation' => ['employee', 'member'],
          'eduPersonPrimaryAffiliation' => 'member',
          'weight' => 750
        ],
        '{SUPANN}RGNC' => [
          'label' => 'Chercheur non-permanent',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member'],
          'eduPersonPrimaryAffiliation' => 'researcher',
          'weight' => 750
        ],
        '{SUPANN}RGNCC' => [
          'label' => 'Contractuel recherche non- doctorant sans enseignement',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member'],
          'eduPersonPrimaryAffiliation' => 'researcher',
          'weight' => 750
        ],
        '{SUPANN}RGNCD' => [
          'label' => 'Doctorant Contractuel sans enseignement',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member'],
          'eduPersonPrimaryAffiliation' => 'researcher',
          'weight' => 750
        ],
        '{SUPANN}RGNE' => [
          'label' => 'Enseignant non-permanent',
          'eduPersonAffiliation' => ['faculty', 'employee', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 750
        ],

        '{SUPANN}RGNF' => [
          'label' => 'Enseignant-chercheur non-permanent',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 750
        ],
        '{SUPANN}RGNFA' => [
          'label' => 'Professeur associé',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 750
        ],
        '{SUPANN}RGNFC' => [
          'label' => 'Contractuel recherche non-doctorant avec enseignement',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 750
        ],
        '{SUPANN}RGNFD' => [
          'label' => 'Doctorant Contractuel avec enseignement',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 750
        ],
        '{SUPANN}RGNS' => [
          'label' => 'Personnel administratif ou technique non-permanent',
          'eduPersonAffiliation' => ['employee', 'member', 'staff'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 750
        ],
        '{SUPANN}RGNSP' => [
          'label' => 'Apprenti',
          'eduPersonAffiliation' => ['employee', 'member', 'staff'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 750
        ],
        '{SUPANN}RGP' => [
          'label' => 'Personnel géré permanent',
          'eduPersonAffiliation' => ['employee', 'member'],
          'eduPersonPrimaryAffiliation' => 'member',
          'weight' => 800
        ],
        '{SUPANN}RGPE' => [
          'label' => 'Enseignant',
          'eduPersonAffiliation' => ['faculty', 'employee', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 750
        ],
        '{SUPANN}RGPET' => [
          'label' => 'Enseignant titulaire',
          'eduPersonAffiliation' => ['faculty', 'employee', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 750
        ],
        '{SUPANN}RGPF' => [
          'label' => 'Enseignant-chercheur',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 800
        ],
        '{SUPANN}RGPFT' => [
          'label' => 'Enseignant-chercheur titulaire',
          'eduPersonAffiliation' => ['faculty', 'employee', 'researcher', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 800
        ],
        '{SUPANN}RGPST' => [
          'label' => 'Personnel administratif ou technique titulaire',
          'eduPersonAffiliation' => ['employee', 'member', 'staff'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 800
        ],

        '{SUPANN}RHTC' => [
          'label' => 'Chercheur co-tutélaire',
          'eduPersonAffiliation' => ['faculty', 'researcher', 'member'],
          'eduPersonPrimaryAffiliation' => 'researcher',
          'weight' => 780
        ],
        '{SUPANN}RHTCE' => [
          'label' => 'Chercheur EPSCP hébergé',
          'eduPersonAffiliation' => ['faculty', 'researcher', 'member'],
          'eduPersonPrimaryAffiliation' => 'researcher',
          'weight' => 780
        ],
        '{SUPANN}RHJCF' => [
          'label' => 'Apprenant chercheur hébergé',
          'eduPersonAffiliation' => ['faculty', 'researcher', 'member'],
          'eduPersonPrimaryAffiliation' => 'researcher',
          'weight' => 580
        ],
        '{SUPANN}RHJSG' => [
          'label' => 'Stagiaire hébergé',
          'eduPersonAffiliation' => ['member', 'staff'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 580
        ],
        '{SUPANN}RHLE' => [
          'label' => 'Enseignant sous convention',
          'eduPersonAffiliation' => ['faculty', 'member', 'teacher'],
          'eduPersonPrimaryAffiliation' => 'faculty',
          'weight' => 720
        ],
        '{SUPANN}RHLS' => [
          'label' => 'Personnel administratif ou technique sous convention',
          'eduPersonAffiliation' => ['member', 'staff'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 720
        ],
        '{SUPANN}RHMF' => [
          'label' => 'Émérite',
          'eduPersonAffiliation' => ['faculty', 'researcher', 'emeritus', 'member'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 780
        ],
        '{SUPANN}RHTSO' => [
          'label' => "Personnel administratif ou technique d'organisme de recherche",
          'eduPersonAffiliation' => ['member', 'staff'],
          'eduPersonPrimaryAffiliation' => 'staff',
          'weight' => 780
        ],
      ];

      foreach ($defaultPopulationCodes as $code => $value) {
        $processedPopulationCodes[$code] = TRUE;

        $dn    = 'fdSupannPopulationCodeName=' . $code . ',ou=populationcodes,ou=supannobjects,' . $this->base;
        $attrs = [
          'objectClass' => 'fdSupannPopulationCode',
          'fdSupannPopulationCodeName' => $code,
          'fdSupannLabel' => $value['label'],
          'fdSupannPopulationEduPersonAffiliation' => $value['eduPersonAffiliation'],
          'fdSupannPopulationEduPersonPrimaryAffiliation' => $value['eduPersonPrimaryAffiliation'],
          'fdSupannPopulationCodeWeight' => $value['weight'],
        ];

        echo 'Adding default population code ' . $dn . "\n";
        try {
          // Probably type error because value['eduPersonAffiliation'] is also an array
          // @phpstan-ignore argument.type
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default population code "' . $code . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default supannCivilite
      $mainCivilite = [
        "Mme" => "Mme",
        "M."  => "M.",
      ];

      foreach ($mainCivilite as $civilite => $label) {
        $dn    = 'fdSupannCiviliteName=' . $civilite .',ou=civilite,ou=supannobjects,' . $this->base;
        echo 'Adding civilite ' . $dn . "\n";
        $attrs = [
          'objectClass'            => 'fdSupannCivilite',
          'fdSupannCiviliteName'      => $civilite,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default civilite "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default supannConsentementsObjects
      $mainConsentementsObjects = [
        "JPEGPHOTO"       => "Photo",
        "MAIL"            => "Email",
        "MOBILE"          => "Mobile",
        "SUPANNMAILPERSO" => "Supann e-mail personnel"
      ];

      foreach ($mainConsentementsObjects as $consentObject => $label) {
        $dn    = 'fdSupannConsentObjectName=' . $consentObject .',ou=consent,ou=supannobjects,' . $this->base;
        echo 'Adding consentObject ' . $dn . "\n";
        $attrs = [
          'objectClass'               => 'fdSupannConsentObject',
          'fdSupannConsentObjectName' => $consentObject,
          'fdSupannLabel'             => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default consentObject "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default supannConsentementsTypes
      $mainConsentementsTypes = [
        "PUBLIC"     => "Publique",
        "AUTH"       => "Authentification",
        "PR"         => "Personnes ressources",
        "APPRENANTS" => "Apprenants",
        "INTERNE"    => "Interne",
        "EDUGAIN"    => "EduGAIN",
        "FER"        => "Fédération",
        "CGU"        => "Cgu"
      ];

      foreach ($mainConsentementsTypes as $consentType => $label) {
        $dn    = 'fdSupannConsentTypeName=' . $consentType .',ou=consent,ou=supannobjects,' . $this->base;
        echo 'Adding consentType ' . $dn . "\n";
        $attrs = [
          'objectClass'             => 'fdSupannConsentType',
          'fdSupannConsentTypeName' => $consentType,
          'fdSupannLabel'           => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default consentType "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add COMPTE and MAIL ressource
      $mainRessources = [
        "COMPTE" => "Compte",
        "MAIL"   => "Mail"
      ];

      foreach ($mainRessources as $resource => $label) {
        $dn    = 'fdSupannRessourceName=' . $resource .',ou=ressources,ou=supannobjects,' . $this->base;
        echo 'Adding ressource ' . $dn . "\n";
        $attrs = [
          'objectClass'            => 'fdSupannRessource',
          'fdSupannRessourceName'  => $resource,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default ressources "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default states
      $mainStates = [
        "A" => "Active",
        "I" => "Inactive",
        "S" => "Suspendu"
      ];

      foreach ($mainStates as $state => $label) {
        $dn    = 'fdSupannStateName=' . $state .',ou=states,ou=supannobjects,' . $this->base;
        echo 'Adding states ' . $dn . "\n";
        $attrs = [
          'objectClass'            => 'fdSupannRessourceState',
          'fdSupannStateName'      => $state,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default states "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Label array for matching substate and label
      $substateLabels = [
        "SupannAnticipe"            => "Anticipé",
        "SupannActif"               => "Active",
        "SupannSursis"              => "Sursis",
        "SupannPrecree"             => "Pré-créé",
        "SupannCree"                => "Créé",
        "SupannExpire"              => "Expiré",
        "SupannInactif"             => "Inactif",
        "SupannSupprDonnees"        => "Suppression des données",
        "SupannSupprCompte"         => "Supression définitive",
        "SupannVerrouille"          => "Verrouillé",
        "SupannVerrouAdministratif" => "Verouillage administratif",
        "SupannVerrouTechnique"     => "Verouillage technique"
      ];

      $stateSubstateLink = [
        "A" => ["SupannAnticipe", "SupannActif", "SupannSursis"],
        "I" => [
          "SupannPrecree", "SupannCree", "SupannExpire",
          "SupannInactif", "SupannSupprDonnees", "SupannSupprCompte",
          "SupannVerrouille", "SupannVerrouAdministratif", "SupannVerrouTechnique"
        ],
        "S" => ["SupannVerrouille", "SupannVerrouAdministratif", "SupannVerrouTechnique"]
      ];

      // Add default fdSupannMailPriveTypes
      $defaultMailPriveTypes = [
        'PERSO'   => 'Personnel',
        'PARENTS' => 'Representant Legal',
        'PRO'     => 'Professionnel',
        'SECOURS' => 'Urgence',
        'TEMP'    => 'Temporaire'
      ];

      foreach ($defaultMailPriveTypes as $name => $label) {
        $dn    = 'fdSupannName=' . $name .',ou=mail,ou=prive,ou=supannobjects,' . $this->base;
        echo 'Adding name ' . $dn . "\n";
        $attrs = [
          'objectClass'   => 'fdSupannPriveMail',
          'fdSupannName'  => $name,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default fdSupannMailPriveTypes "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default fdSupannTelephonePriveTypes
      $defaultTelephonePriveTypes = [
        'MOBPERSO'    => 'GSM personnel',
        'FIXEPERSO'   => 'Ligne téléphonique personnelle',
        'MOBPARENTS'  => 'GSM du représentant légal',
        'FIXEPARENTS' => 'Ligne téléphonique du représentant légal',
        'MOBPRO'      => 'GSM Professionnel',
        'FIXEPRO'     => 'Ligne téléphonique professionnelle',
        'SECOURS'     => 'Téléphone pour les urgences'
      ];

      foreach ($defaultTelephonePriveTypes as $name => $label) {
        $dn    = 'fdSupannName=' . $name .',ou=telephone,ou=prive,ou=supannobjects,' . $this->base;
        echo 'Adding name ' . $dn . "\n";
        $attrs = [
          'objectClass'   => 'fdSupannPriveTelephone',
          'fdSupannName'  => $name,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default fdSupannTelephonePriveTypes "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default fdSupannAdressePostalePriveTypes
      $defaultAdressePostalePriveTypes = [
        'PERSO'   => 'Personnel',
        'PARENTS' => 'Représentant légal',
        'PRO'     => 'Professionnel',
        'TEMP'    => 'Temporaire'
      ];

      foreach ($defaultAdressePostalePriveTypes as $name => $label) {
        $dn    = 'fdSupannName=' . $name .',ou=adressePostale,ou=prive,ou=supannobjects,' . $this->base;
        echo 'Adding name ' . $dn . "\n";
        $attrs = [
          'objectClass'   => 'fdSupannPriveAdressePostale',
          'fdSupannName'  => $name,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default fdSupannAdressePostalePriveTypes "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default fdSupannObjectCMSType
      $defaultfdSupannObjectCMSTypes = [
        'etudiant'    => 'étudiant',
        'personnel'   => 'professionnelle',
        'visiteur'    => 'visiteur, anonyme',
        'invite'      => 'invité, nominative',
        'lecteur'     => 'lecteur de bibliothèque',
        'prestataire' => 'prestataire de services',
        'vehicule'    => 'véhicule',
        'externe'     => 'externe',
      ];

      foreach ($defaultfdSupannObjectCMSTypes as $name => $label) {
        $dn    = 'fdSupannName=' . $name .',ou=cms,ou=supannobjects,' . $this->base;
        echo 'Adding name ' . $dn . "\n";
        $attrs = [
          'objectClass'   => 'fdSupannObjectCMSType',
          'fdSupannName'  => $name,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default fdSupannObjectCMSTypes "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Add default fdSupannObjectCMSType
      $defaultfdSupannObjectCMSFormats = [
        'MIFARE:XLSB' => 'Mifare XLSB',
      ];

      foreach ($defaultfdSupannObjectCMSFormats as $name => $label) {
        $dn    = 'fdSupannName=' . $name .',ou=cms,ou=supannobjects,' . $this->base;
        echo 'Adding name ' . $dn . "\n";
        $attrs = [
          'objectClass'   => 'fdSupannObjectCMSFormat',
          'fdSupannName'  => $name,
          'fdSupannLabel' => $label,
        ];
        try {
          $result = $this->ldap->add($dn, $attrs);
          $result->assert();
        } catch (Exception $e) {
          echo 'Failed to add default fdSupannObjectCMSFormats "' . $dn . '": ' . $e->getMessage() . "\n";
        }
      }

      // Complete the substateLabels with fdSupannRessourceSubStatesLabels
      if ($list->count() > 0) {
        echo 'Complete substateLabels with fdSupannRessourceSubStatesLabels' . "\n";
        foreach ($list as $dn => $entries) {
          foreach ($entries as $key => $values) {
            foreach ($values as $i => $entry) {
              if ($key == 'fdSupannRessourceSubStatesLabels') {
                $substate = explode(':', $entry)[0];
                $label    = explode(':', $entry)[1];

                // Add $substate => $label
                echo 'Add substate "' . $substate . '" => "' . $label . '" to substateLabels' . "\n";
                $substateLabels += [ $substate => $label ];
              }
            }
          }
        }
      } else {
        // No entry in configuration but still try to add the default substate
        foreach ($substateLabels as $substate => $substateLabel) {
          $dn    = 'fdSupannSubStateName=' . $substate .',ou=substates,ou=supannobjects,' . $this->base;
          echo 'Adding substate ' . $dn . "\n";
          $attrs = [
            'objectClass'            => 'fdSupannRessourceSubState',
            'fdSupannSubStateName'   => $substate,
            'fdSupannLabel'          => $substateLabel,
          ];
          try {
            $result = $this->ldap->add($dn, $attrs);
            $result->assert();
          } catch (Exception $e) {
            echo 'Failed to add default substates "' . $dn . '": ' . $e->getMessage() . "\n";
          }
        }

        foreach ($stateSubstateLink as $state => $subStateArray) {
          foreach ($subStateArray as $substate) {
            // Add substate to the correct state
            $dnState = 'fdSupannStateName=' . $state .',ou=states,ou=supannobjects,' . $this->base;
            echo 'Link substate ' . $substate . ' for state ' . $state . PHP_EOL;
            try {
              $result = $this->ldap->mod_add($dnState, [
                "fdSupannSubStateList" => 'fdSupannSubStateName=' . $substate .',ou=substates,ou=supannobjects,' . $this->base
              ]);
              $result->assert();
            } catch (Exception $e) {
              echo 'Failed to add link or default substates "' . $dn . '": ' . $e->getMessage() . "\n";
            }
          }
        }
      }

      if ($list->count() > 0) {
        if ($this->askYnQuestion('Do you want to migrate the SupannObjects?')) {
          foreach ($list as $dn => $entries) {
            foreach ($entries as $key => $values) {
              foreach ($values as $i => $entry) {
                try {
                  if ($key == 'fdSupannRessourceSubStates') {
                    $state    = explode(':', $entry)[1];
                    $substate = explode(':', $entry)[2];

                    // Get the defined label if it exists
                    echo 'Search substate label for "' . $substate . '"' . "\n";
                    if (isset($substateLabels[$substate])) {
                      $substateLabel = $substateLabels[$substate];
                      echo 'Label for "' . $substate . '" = "' . $substateLabel . '"' . "\n";
                    } else {
                      $substateLabel = $substate;
                      echo 'Label for "' . $substate . '" = "' . $substateLabel . '"' . "\n";
                    }

                    $dn    = 'fdSupannSubStateName=' . $substate .',ou=substates,ou=supannobjects,' . $this->base;
                    echo 'Adding substate ' . $dn . "\n";
                    $attrs = [
                      'objectClass'            => 'fdSupannRessourceSubState',
                      'fdSupannSubStateName'   => $substate,
                      'fdSupannLabel' => $substateLabel,
                    ];

                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();

                    // Add substate to the correct state
                    $dnState = 'fdSupannStateName=' . $state .',ou=states,ou=supannobjects,' . $this->base;
                    echo 'Link substate ' . $dn . ' to state ' . $dnState . "\n";
                    $result = $this->ldap->mod_add($dnState, [
                      "fdSupannSubStateList" => $dn
                    ]);
                    $result->assert();
                  } else if ($key == 'fdSupannRessourceLabels') {
                    $resource = explode(':', $entry)[0];
                    $label    = explode(':', $entry)[1];

                    $dn    = 'fdSupannRessourceName=' . $resource .',ou=ressources,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'            => 'fdSupannRessource',
                      'fdSupannRessourceName'  => $resource,
                      'fdSupannLabel' => $label,
                    ];
                    echo 'Adding ressource ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannCiviliteValues') {
                    $name  = $entry;
                    $label = $entry;

                    $dn    = 'fdSupannCiviliteName=' . $name .',ou=ressources,ou=civilite,' . $this->base;
                    $attrs = [
                      'objectClass'            => 'fdSupannCivilite',
                      'fdSupannCiviliteName'  => $name,
                      'fdSupannLabel' => $label,
                    ];
                    echo 'Adding civilite ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdMainPopulationCodeConf' || $key == 'fdLocalPopulationCodeConf') {
                    $name  = $entry;
                    $label = $entry;

                    if (isset($processedPopulationCodes[$name])) {
                      continue;
                    }
                    $processedPopulationCodes[$name] = TRUE;

                    $dn    = 'fdSupannPopulationCodeName=' . $name .',ou=populationcodes,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannPopulationCode',
                      'fdSupannPopulationCodeName' => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding population code ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannConsentementObjects') {
                    $name  = explode(';', $entry)[0];
                    $label = explode(';', $entry)[1];

                    $dn    = 'fdSupannConsentObjectName=' . $name .',ou=consent,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannConsentObject',
                      'fdSupannConsentObjectName'  => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding consent object ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannConsentementTypes') {
                    $name  = explode(';', $entry)[0];
                    $label = explode(';', $entry)[1];

                    $dn    = 'fdSupannConsentTypeName=' . $name .',ou=consent,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannConsentType',
                      'fdSupannConsentTypeName'    => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding consent type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannMailPriveTypes') {
                    $name  = explode(':', $entry)[0];
                    $label = explode(':', $entry)[1];

                    $dn    = 'fdSupannName=' . $name .',ou=mail,ou=prive,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannPriveMail',
                      'fdSupannName'               => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding fdSupannMailPriveTypes type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannTelephonePriveTypes') {
                    $name  = explode(':', $entry)[0];
                    $label = explode(':', $entry)[1];

                    $dn    = 'fdSupannName=' . $name .',ou=telephone,ou=prive,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannPriveTelephone',
                      'fdSupannName'               => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding fdSupannTelephonePriveTypes type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannAdressePostalePriveeTypes') {
                    $name  = explode(':', $entry)[0];
                    $label = explode(':', $entry)[1];

                    $dn    = 'fdSupannName=' . $name .',ou=adressePostale,ou=prive,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannPriveAdressePostale',
                      'fdSupannName'               => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding fdSupannAdressePostalePriveeTypes type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannCMSTypes') {
                    $name  = explode(';', $entry)[0];
                    $label = explode(';', $entry)[1];

                    $dn    = 'fdSupannName=' . $name .',ou=cms,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannObjectCMSType',
                      'fdSupannName'               => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding fdSupannObjectCMSType type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannCMSSources') {
                    $name  = $entry;
                    $label = $entry;

                    $dn    = 'fdSupannName=' . $name .',ou=cms,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannObjectCMSSource',
                      'fdSupannName'               => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding fdSupannObjectCMSSource type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannCMSFormats') {
                    $name  = explode(';', $entry)[0];
                    $label = explode(';', $entry)[1];

                    $dn    = 'fdSupannName=' . $name .',ou=cms,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannObjectCMSFormat',
                      'fdSupannName'               => $name,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding fdSupannCMSFormats type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  } else if ($key == 'fdSupannCMSAppDomains') {
                    $name  = explode(';', $entry)[0];
                    $label = explode(';', $entry)[1];

                    $dn    = 'fdSupannName=' . $name . ':' . $label .',ou=cms,ou=supannobjects,' . $this->base;
                    $attrs = [
                      'objectClass'                => 'fdSupannObjectCMSAppDomain',
                      'fdSupannName'               => $name . ':' . $label,
                      'fdSupannLabel'              => $label,
                    ];
                    echo 'Adding fdSupannCMSAppDomains type ' . $dn . "\n";
                    $result = $this->ldap->add($dn, $attrs);
                    $result->assert();
                  }
                } catch (Exception $e) {
                  echo 'Failed to add entry "' . $entry . '": ' . $e->getMessage() . "\n";
                }
              }
            }
            try {
              echo 'Delete supannObjects from configuration' . "\n";
              $result = $this->ldap->mod_del('cn=config,ou=fusiondirectory,' . $this->base, $entries);
              $result->assert();
              echo 'Add supannObjects RDN to configuration' . "\n";
              $result = $this->ldap->mod_add('cn=config,ou=fusiondirectory,' . $this->base, [
                "fdSupannObjectsRDN"           => "ou=supannobjects",
                "fdSupannRessourceRDN"         => "ou=ressources,ou=supannobjects",
                "fdSupannStateRDN"             => "ou=states,ou=supannobjects",
                "fdSupannSubStateRDN"          => "ou=substates,ou=supannobjects",
                "fdSupannPopulationCodeRDN"    => "ou=populationcodes,ou=supannobjects"
              ]);
              $result->assert();
            } catch (Exception $e) {
              echo 'Failed to delete the SupannObjects entries: ' . $e->getMessage() . "\n";
            }
          }
        }
      }
    } catch (Exception $e) {
      echo 'No fdSupannRessourceLabels, fdSupannRessourceSubStates, fdSupannRessourceSubStatesLabels, fdSupannCiviliteValues, fdMainPopulationCodeConf or fdLocalPopulationCodeConf attributes found in configuration: '
         . $e->getMessage() . "\n";
    }
  }

  /**
   * Migrate SupannLists to SupannObjects
   * @param string $filepath filepath that we will migrate in Supann Objects
   * @throws Exception
   */
  protected function cmdMigrateSupannLists ($filepath): void
  {
    try {
      $this->readFusionDirectoryConfigurationFileAndConnectToLdap();
    } catch (Exception | SodiumException $e) {
    }

    if ($this->verbose()) {
      printf('Reading $filepath' . "\n");
    }

    try {
      $ou        = 'ou=supannlists';
      $ouName    = 'supannlists';
      echo 'Create ou=supannlists branch' . "\n";
      $branchAdd = $this->ldap->add(
        $ou . ',' . $this->base,
        [
          'ou'          => $ouName,
          'objectClass' => 'organizationalUnit',
        ]
      );
      $branchAdd->assert();
    } catch (Exception $e) {
      echo "Exception: " . $e->getMessage() . PHP_EOL;
    }

    if (($handle = fopen($filepath, "r")) !== FALSE) {
      $dnsLists = [];
      while (($fields = fgetcsv($handle, NULL, ";", "\"", "\\")) !== FALSE) {
        // Skip line with # at beginning
        if (str_starts_with($fields[0], "#")) {
          continue;
        }

        // Process based on filename
        $filename = basename($filepath);

        if (strpos($filename, "activite") !== FALSE) {
          // Activite
          try {
            $ou        = 'ou=activite';
            $ouName    = 'activite';
            echo 'Create ou=activite branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=activite,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannActivite";
        } else if (strpos($filename, "corps") !== FALSE) {
          // Corps
          try {
            $ou        = 'ou=corps';
            $ouName    = 'corps';
            echo 'Create ou=corps branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=corps,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannCorps";
        } else if (strpos($filename, "discipline") !== FALSE) {
          // Discipline
          try {
            $ou        = 'ou=discipline';
            $ouName    = 'discipline';
            echo 'Create ou=discipline branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=discipline,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannDiscipline";
        } else if (strpos($filename, "entite") !== FALSE) {
          // Entite
          try {
            $ou        = 'ou=entite';
            $ouName    = 'entite';
            echo 'Create ou=entite branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=entite,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannEntite";
        } else if (strpos($filename, "etablissement") !== FALSE) {
          // Etablissement
          try {
            $ou        = 'ou=etablissement';
            $ouName    = 'etablissement';
            echo 'Create ou=etablissement branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=etablissement,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannEtablissement";
        } else if (strpos($filename, "etuetape") !== FALSE) {
          // EtuEtape
          try {
            $ou        = 'ou=etuEtape';
            $ouName    = 'etuEtape';
            echo 'Create ou=etuEtape branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=etuEtape,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannEtuEtape";
        } else if (strpos($filename, "etuelementpedagogique") !== FALSE) {
          // EtuEtape
          try {
            $ou        = 'ou=etuElementPedagogique';
            $ouName    = 'etuElementPedagogique';
            echo 'Create ou=etuElementPedagogique branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=etuElementPedagogique,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannEtuElementPedagogique";
        } else if (strpos($filename, "eturegimeinscription") !== FALSE) {
          // EtuRegimeInscription
          try {
            $ou        = 'ou=eturegimeinscription';
            $ouName    = 'eturegimeinscription';
            echo 'Create ou=eturegimeinscription branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=eturegimeinscription,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannEtuRegimeInscription";
        } else if (strpos($filename, "role") !== FALSE) {
          // Role
          try {
            $ou        = 'ou=role';
            $ouName    = 'role';
            echo 'Create ou=role branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=role,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupannRole";
        } else if (strpos($filename, "typediplome") !== FALSE) {
          // TypeDiplome
          try {
            $ou        = 'ou=typediplome';
            $ouName    = 'typediplome';
            echo 'Create ou=typediplome branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=typediplome,ou=supannlists,";
          $name        = $fields[0];
          $label       = $fields[1];
          $objectClass = "fdSupanntypeDiplome";
        } else if (strpos($filename, "diplome") !== FALSE) {
          // Diplome
          // It must be after typeDiplome beceause diplome also match typeDiplome string
          try {
            $ou        = 'ou=diplome';
            $ouName    = 'diplome';
            echo 'Create ou=diplome branch' . "\n";
            $branchAdd = $this->ldap->add(
              $ou . ',ou=supannlists,' . $this->base,
              [
                'ou'          => $ouName,
                'objectClass' => 'organizationalUnit',
              ]
            );
            $branchAdd->assert();
          } catch (Exception $e) {
            echo "Exception: " . $e->getMessage() . PHP_EOL;
          }

          $type        = explode('_', $filename)[0];
          $prefix      = explode('_', $filename)[1];
          $rdn         = "ou=diplome,ou=supannlists,";
          $name        = $fields[0];
          $typedip     = $fields[1];
          $sect        = $fields[2];
          $label       = $fields[3] . ';' . $fields[4];
          $objectClass = "fdSupannDiplome";
        } else {
          $type = explode('_', $filename)[0];
          echo "Type " . $type . " is not managed" . PHP_EOL;
          return;
        }

        // Exit if type or prefix is empty
        if (empty($type) || empty($prefix)) {
          echo "Type or Prefix is empty, they are mandatory" . PHP_EOL;
          return;
        }

        // Create object in LDAP differently based on the type
        if ($type == 'diplome') {
          $dn    = 'fdSupannName={' . $prefix . '}' . $name . ',' . $rdn . $this->base;
          $attrs = [
            'objectClass'              => $objectClass,
            'fdSupannName'             => '{' . $prefix . '}' . $name,
            'fdSupannLabel'            => $label,
            // @phpstan-ignore variable.undefined
            'fdSupannDiplomeType'      => '{SISE}' . $typedip,
            // @phpstan-ignore variable.undefined
            'fdSupannDisciplineSector' => '{SISE}' . $sect
          ];

          try {
            echo 'Create ' . $dn . "\n";
            $result = $this->ldap->add($dn, $attrs);
            $result->assert();

            // Add $dn to $dnsList
            $dnsLists[] = $dn;
          } catch (Exception $e) {
            echo "Failed to add $dn:" . $e->getMessage() . "\n";
            $dnsLists[] = $dn;
          }
        } else {
          $dn    = 'fdSupannName={' . $prefix . '}' . $name . ',' . $rdn . $this->base;
          $attrs = [
            'objectClass'   => $objectClass,
            'fdSupannName'  => '{' . $prefix . '}' . $name,
            'fdSupannLabel' => $label
          ];

          try {
            echo 'Create ' . $dn . "\n";
            $result = $this->ldap->add($dn, $attrs);
            $result->assert();

            // Add $dn to $dnsList
            $dnsLists[] = $dn;
          } catch (Exception $e) {
            echo "Failed to add $dn:" . $e->getMessage() . "\n";
            $dnsLists[] = $dn;
          }
        }
      }

      fclose($handle);

      // Create type branch under ou=prefix
      try {
        $ou = 'ou=' . $ouName;
        echo 'Create ou=' . $ouName . ' branch under ou=prefix' . "\n";
        $branchAdd = $this->ldap->add(
          $ou . ',ou=prefix,ou=supannlists,' . $this->base,
          [
            'ou'          => $ouName,
            'objectClass' => 'organizationalUnit',
          ]
        );
        $branchAdd->assert();
      } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . PHP_EOL;
      }

      // Create the supannPrefix that link all the supannLists together
      try {
        // @phpstan-ignore variable.undefined
        $dn    = 'fdSupannName=' . $prefix . ',ou=' . $ouName . ',ou=prefix,ou=supannlists,' . $this->base;

        // Remove the array if there is only 1 element
        if (count($dnsLists) == 1) {
          $dnsLists = $dnsLists[0];
        }

        $attrs = [
          'objectClass'   => [
            'fdSupannPrefix',
          ],
          // @phpstan-ignore variable.undefined
          'fdSupannName'  => $prefix,
          // @phpstan-ignore variable.undefined
          'fdSupannLabel' => $prefix,
          'fdSupannList'  => $dnsLists,
          // @phpstan-ignore variable.undefined
          'fdSupannType'  => ucfirst($type),
          'description'   => 'Prefix pour ' . $ouName
        ];

        echo 'Create ' . $dn . "\n";

        $result = $this->ldap->add($dn, $attrs);
        $result->assert();
      } catch (Exception $e) {
        // @phpstan-ignore variable.undefined
        echo "Failed to add $dn:" . $e->getMessage() . "\n";
      }
    }
  }


  /**
   * Migrate supann label attributes from fdSupannRessourceLabel/fdSupannCiviliteLabel to generic fdSupannLabel
   * @throws Exception
   */
  protected function cmdMigrateSupannLabelAttributes (): void
  {
    try {
      $this->readFusionDirectoryConfigurationFileAndConnectToLdap();
    } catch (Exception | SodiumException $e) {
      echo $e->getMessage();
      return;
    }

    $filter = '(|(fdSupannRessourceLabel=*)(fdSupannCiviliteLabel=*)(fdSupannConsentTypeLabel=*)(fdSupannConsentObjectLabel=*))';
    $ldap = $this->ldap->search($this->base, $filter,
        ['dn', 'fdSupannRessourceLabel', 'fdSupannCiviliteLabel', 'fdSupannConsentTypeLabel', 'fdSupannConsentObjectLabel']);
    $ldap->assert();

    $count = 0;
    foreach ($ldap as $dn => $attrs) {
      $oldLabel = $attrs['fdSupannRessourceLabel'][0]
                ?? $attrs['fdSupannCiviliteLabel'][0]
                ?? $attrs['fdSupannConsentTypeLabel'][0]
                ?? $attrs['fdSupannConsentObjectLabel'][0]
                ?? NULL;
      if ($oldLabel === NULL) {
        continue;
      }

      echo "Migrating $dn: setting fdSupannLabel='$oldLabel'\n";

      try {
        $result = $this->ldap->mod_add($dn, ['fdSupannLabel' => $oldLabel]);
        $result->assert();

        if (!empty($attrs['fdSupannRessourceLabel'])) {
          $result = $this->ldap->mod_del($dn, ['fdSupannRessourceLabel' => []]);
          $result->assert();
        }
        if (!empty($attrs['fdSupannCiviliteLabel'])) {
          $result = $this->ldap->mod_del($dn, ['fdSupannCiviliteLabel' => []]);
          $result->assert();
        }
        if (!empty($attrs['fdSupannConsentTypeLabel'])) {
          $result = $this->ldap->mod_del($dn, ['fdSupannConsentTypeLabel' => []]);
          $result->assert();
        }
        if (!empty($attrs['fdSupannConsentObjectLabel'])) {
          $result = $this->ldap->mod_del($dn, ['fdSupannConsentObjectLabel' => []]);
          $result->assert();
        }

        $count++;
      } catch (Exception $e) {
        echo "Failed to migrate $dn: " . $e->getMessage() . "\n";
      }
    }

    echo "Migrated $count entries to fdSupannLabel\n";
  }

  /**
   * Migrate interfaces from FD<1.4 to FD>=1.4
   * @throws Exception
   */
  protected function cmdMigrateInterfaces (): void
  {
    try {
      $this->readFusionDirectoryConfigurationFileAndConnectToLdap();
    } catch (Exception | SodiumException $e) {
      echo $e->getMessage();
    }

    $entriesToMigrate = [];
    $entriesToIgnore  = [];

    $systemOCs = ['fdWorkstation', 'fdServer', 'fdTerminal', 'fdPrinter', 'fdPhone', 'fdMobilePhone', 'device'];

    $list = $this->ldap->search(
      $this->base, '(&(|(objectClass=' . implode(')(objectClass=', $systemOCs) . '))(|(ipHostNumber=*)(macAddress=*)))'
    );
    $list->assert();

    foreach ($list as $dn => $entry) {
      $list2 = $this->ldap->search($dn, '(objectClass=fdNetworkInterface)', [], 'one');
      $list2->assert();
      if ($list2->count() == 0) {
        $macs = $entry['macAddress'] ?? [];
        if (count($macs) > 1) {
          $entriesToIgnore[$dn] = $entry;
          continue;
        }
        $entriesToMigrate[$dn] = $entry;
      }
    }

    if (count($entriesToMigrate) > 0) {
      echo 'The following systems are missing an interface node and can be migrated automatically:' . "\n";
      foreach ($entriesToMigrate as $dn => $entry) {
        $macs = $entry['macAddress'] ?? [];
        $ips  = $entry['ipHostNumber'];
        echo $dn;
        if (count($macs) > 0) {
          echo ' with MAC ' . implode(', ', $macs);
        } else {
          echo ' with no MAC';
        }
        if (count($ips) > 0) {
          echo ' and IP ' . implode(', ', $ips) . "\n";
        } else {
          echo ' and no IP' . "\n";
        }
      }
      echo "\n";

      if ($this->askYnQuestion('Migrate these systems by adding an interface node')) {
        $interface_cn = $this->askUserInput('Please enter the name for interfaces created by this migration', 'eth0');
        $count        = 0;
        foreach ($entriesToMigrate as $dn => $entry) {
          $macs      = $entry['macAddress'] ?? [];
          $ips       = $entry['ipHostNumber'];
          $interface = [
            'cn'          => $interface_cn,
            'objectClass' => 'fdNetworkInterface',
          ];

          if (count($macs) > 0) {
            $interface['macAddress'] = $macs;
          }

          if (count($ips) > 0) {
            $interface['ipHostNumber'] = $ips;
          }

          $interface_add = $this->ldap->add("cn=$interface_cn," . $dn, $interface);
          $interface_add->assert();
          $count++;
        }
        echo $count . " entries migrated\n";
      }
    }

    if (count($entriesToIgnore) > 0) {
      echo 'The following systems are missing interfaces nodes but cannot be migrated because they have several MAC addresses:' . "\n";
      foreach ($entriesToIgnore as $dn => $entry) {
        $macs = $entry['macAddress'];
        $ips  = $entry['ipHostNumber'];
        echo $dn;
        if (count($macs) > 0) {
          echo ' with MAC ' . implode(', ', $macs);
        } else {
          echo ' with no MAC';
        }
        if (count($ips) > 0) {
          echo ' and IP ' . implode(', ', $ips) . "\n";
        } else {
          echo ' and no IP' . "\n";
        }
      }
      echo "\n";
      echo 'Please edit them by hand in FusionDirectory to add interfaces' . "\n";
    }

    if ((count($entriesToMigrate) == 0) && (count($entriesToIgnore) == 0)) {
      echo "\n" . 'No systems are missing interfaces, nothing to do' . "\n";
    }
  }

  /**
   * Print a LDIF file removing attributes which have been deprecated
   * @throws Exception
   * @throws SodiumException
   */
  protected function cmdLdifDeprecated (): void
  {
    $this->readFusionDirectoryConfigurationFileAndConnectToLdap();

    [$attributes, $classes] = $this->getDeprecated();

    $filterAttrs = '(|' . implode('', array_map(
        function ($attribute) {
          $at = Ldap\Schema::parseDefinition($attribute);
          return '(' . $at['NAME'] . '=*)';
        },
        $attributes
      )) . ')';

    $list = $this->ldap->search($this->base, $filterAttrs, ['*']);
    $list->assert();

    if ($list->count() > 0) {
      foreach ($list as $dn => $entry) {
        echo 'dn:' . $dn . "\n";
        echo 'changetype:modify' . "\n";
        foreach ($attributes as $attribute) {
          $at = Ldap\Schema::parseDefinition($attribute);
          if (isset($entry[$at['NAME']])) {
            echo 'delete:' . $at['NAME'] . "\n-\n";
          }
        }
        echo "\n";
      }
    } else {
      echo '# There are no entries in the LDAP using obsolete attributes' . "\n";
    }

    $filterClasses = '(|' . implode('', array_map(
        function ($class) {
          $oc = Ldap\Schema::parseDefinition($class);
          return '(objectClass=' . $oc['NAME'] . ')';
        },
        $classes
      )) . ')';

    $list = $this->ldap->search($this->base, $filterClasses, ['dn']);
    $list->assert();

    if ($list->count() > 0) {
      echo "# WARNING: There are entries in the LDAP using obsolete classes, you need to edit them manually\n";
    } else {
      echo "# There are no entries in the LDAP using obsolete classes\n";
    }
  }

  /**
   * Migrate fdSnapshotBase from full DN to relative OU
   * @throws Exception|\SodiumException
   */
  protected function cmdMigrateSnapshotBase (): void
  {
    try {
      $this->readFusionDirectoryConfigurationFileAndConnectToLdap();
    } catch (Exception | \SodiumException $e) {
      echo $e->getMessage();
      return;
    }

    $configdn = 'cn=config,ou=fusiondirectory,' . $this->base;

    try {
      $list = $this->ldap->search(
        $configdn,
        '(fdSnapshotBase=*)',
        ['fdSnapshotBase']
      );
      $list->assert();
    } catch (Exception $e) {
      echo 'No fdSnapshotBase found in configuration: ' . $e->getMessage() . "\n";
      return;
    }

    if ($list->count() === 0) {
      echo "No fdSnapshotBase attribute found in configuration, nothing to migrate.\n";
      return;
    }

    foreach ($list as $dn => $entry) {
      $oldValue = $entry['fdSnapshotBase'][0] ?? '';
      if ($oldValue === '') {
        echo "fdSnapshotBase is empty, nothing to migrate.\n";
        continue;
      }

      // Already relative OU (no comma = relative)
      if (strpos($oldValue, ',') === FALSE) {
        echo "fdSnapshotBase is already in relative format: '$oldValue', nothing to migrate.\n";
        continue;
      }

      // Extract relative OU from full DN
      // e.g. "ou=snapshots,dc=test-fusiondirectory,dc=org" → "ou=snapshots"
      $relativeOU = explode(',', $oldValue)[0];

      echo "Migrating fdSnapshotBase from '$oldValue' to '$relativeOU'\n";

      if ($this->askYnQuestion('Do you want to migrate?')) {
        try {
          $result = $this->ldap->mod_replace($dn, ['fdSnapshotBase' => $relativeOU]);
          $result->assert();
          echo "fdSnapshotBase migrated successfully.\n";
        } catch (Exception $e) {
          echo 'Failed to migrate fdSnapshotBase: ' . $e->getMessage() . "\n";
        }
      } else {
        echo "Skipping migration.\n";
      }
    }
  }
}
