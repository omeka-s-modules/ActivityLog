<?php
namespace ActivityLog;

use ActivityLog\Entity\ActivityLogEvent;
use Composer\Semver\Comparator;
use DateTime;
use DateTimeZone;
use Exception;
use Omeka\Module\AbstractModule;
use Omeka\Permissions\Acl;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Form\Element;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;

class Module extends AbstractModule
{
    public function getConfig()
    {
        return include sprintf('%s/config/module.config.php', __DIR__);
    }

    public function onBootstrap(MvcEvent $event)
    {
        parent::onBootstrap($event);

        // The log is a record of what happened, so nobody may change it
        // through the API. The admin roles are named because they are
        // otherwise allowed everything. (Events are still deleted by date on
        // the module's configuration form.)
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        $acl->deny(
            [Acl::ROLE_GLOBAL_ADMIN, Acl::ROLE_SITE_ADMIN],
            'ActivityLog\Api\Adapter\ActivityLogEventAdapter',
            ['create', 'batch_create', 'update', 'batch_update', 'delete', 'batch_delete']
        );
    }

    public function install(ServiceLocatorInterface $services)
    {
        $sql = <<<'SQL'
CREATE TABLE activity_log_event (id INT UNSIGNED AUTO_INCREMENT NOT NULL, user_id INT DEFAULT NULL, timestamp DOUBLE PRECISION NOT NULL, ip VARCHAR(45) DEFAULT NULL, event VARCHAR(255) NOT NULL, resource VARCHAR(255) DEFAULT NULL, resource_identifier VARCHAR(255) DEFAULT NULL, data LONGTEXT DEFAULT NULL COMMENT '(DC2Type:json)', INDEX IDX_FCC8C64DA76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
ALTER TABLE activity_log_event ADD CONSTRAINT FK_FCC8C64DA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL;
SQL;
        $conn = $services->get('Omeka\Connection');
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0;');
        $conn->executeStatement($sql);
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1;');
    }

    public function uninstall(ServiceLocatorInterface $services)
    {
        $conn = $services->get('Omeka\Connection');
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0;');
        $conn->executeStatement('DROP TABLE IF EXISTS activity_log_event;');
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1;');
    }

    public function upgrade($oldVersion, $newVersion, ServiceLocatorInterface $services)
    {
        if (Comparator::lessThan($oldVersion, '1.0.2')) {
            // Earlier versions logged the old and new password hashes when a
            // user's password changed. Remove them from the events already
            // logged, keeping the record that the password changed. (A
            // password set from a link sent by email was logged under the
            // user's Doctrine proxy class.)
            $conn = $services->get('Omeka\Connection');
            $rows = $conn->fetchAllAssociative(
                'SELECT id, data FROM activity_log_event WHERE event = ? AND resource IN (?, ?) AND data LIKE ?',
                ['entity.update.post', 'Omeka\Entity\User', 'DoctrineProxies\__CG__\Omeka\Entity\User', '%passwordHash%']
            );
            foreach ($rows as $row) {
                $data = json_decode($row['data']);
                if (isset($data->entity_changeset->passwordHash)) {
                    $data->entity_changeset->passwordHash = ['[hidden]', '[hidden]'];
                    $conn->update('activity_log_event', ['data' => json_encode($data)], ['id' => $row['id']]);
                }
            }
        }
    }

    public function getConfigForm(PhpRenderer $view)
    {
        $element = new Element\Text('delete_before');
        $element->setLabel($view->translate('Delete events before'));
        $element->setOption('info', $view->translate('The events database table may get very large over time. This may eventually have an impact on the performance of your website. Use this form to reduce the size of the table by deleting events before a certain date.'));
        $element->setAttribute('placeholder', $view->translate('yyyy-mm-dd'));
        return $view->formRow($element);
    }

    public function handleConfigForm(AbstractController $controller)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $conn = $services->get('Omeka\Connection');
        $postData = $controller->params()->fromPost();
        if (isset($postData['delete_before']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $postData['delete_before'])) {
            $dateTime = new DateTime(
                $postData['delete_before'],
                new DateTimeZone($settings->get('time_zone', 'UTC'))
            );
            $deletedCount = $conn->executeStatement(
                'DELETE FROM activity_log_event WHERE timestamp < ?',
                [$dateTime->getTimestamp()]
            );
            $controller->messenger()->addSuccess(sprintf($controller->translate('%s Activity Log events were successfully deleted.'), $deletedCount));
        }
        return true;
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        /*
         * Log login events.
         */
        $sharedEventManager->attach(
            '*',
            'user.login',
            function (Event $event) {
                $eventEntity = new ActivityLogEvent;
                $eventEntity->setEvent('user.login');

                $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                $activityLog->logEvent($eventEntity);
            }
        );

        /*
         * Log logout events.
         *
         * Note that pre-4.2.0 versions of Omeka S did not pass the user entity
         * to handlers. In that case, this will record that a logout occurred
         * but will not associate it with a user.
         */
        $sharedEventManager->attach(
            '*',
            'user.logout',
            function (Event $event) {
                $eventEntity = new ActivityLogEvent;
                $eventEntity->setEvent('user.logout');
                $eventEntity->setUser($event->getTarget());

                $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                $activityLog->logEvent($eventEntity);
            }
        );

        /**
         * Log API adapter events.
         */
        $eventNames = [
            'api.create.post',
            'api.update.post',
            'api.delete.post',
        ];
        foreach ($eventNames as $eventName) {
            $sharedEventManager->attach(
                '*',
                $eventName,
                function (Event $event) {
                    $request = $event->getParam('request');
                    $response = $event->getParam('response');

                    $flushEntityManager = $request->getOption('flushEntityManager', true);
                    if (!$flushEntityManager) {
                        // Assume this operation is a subrequest of a batch
                        // operation and do not log. All information about this
                        // operation can be inferred by the logged batch event.
                        return;
                    }

                    $eventEntity = new ActivityLogEvent;
                    $eventEntity->setEvent($event->getName());
                    $eventEntity->setResource($request->getResource());
                    // The request ID may be an array (e.g. when deleting a site).
                    $resourceIdentifier = $response->getContent()->getId() ?? $request->getId();
                    if (is_array($resourceIdentifier)) {
                        $resourceIdentifier = json_encode($resourceIdentifier);
                    }
                    $eventEntity->setResourceIdentifier($resourceIdentifier);
                    $eventEntity->setData([
                        'request_options' => $request->getOption(),
                        'request_content' => $request->getContent(),
                    ]);

                    $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                    $activityLog->logEvent($eventEntity);
                }
            );
        }

        /*
         * Log media creation.
         *
         * Note that api.create.post does not trigger during media creation
         * becuase it's a subrequest of item create/update.
         */
        $sharedEventManager->attach(
            'Omeka\Entity\Media',
            'entity.persist.post',
            function (Event $event) {
                $entity = $event->getTarget();

                $eventEntity = new ActivityLogEvent;
                $eventEntity->setEvent($event->getName());
                $eventEntity->setResource(get_class($entity));
                $eventEntity->setResourceIdentifier($entity->getId());

                $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                $activityLog->logEvent($eventEntity);
            }
        );

        /*
         * Log user update.
         *
         * Note that api.update.post contains limited data about a media update.
         * This way we can log password changes, and any other changes that
         * occur.
         */
        $sharedEventManager->attach(
            'Omeka\Entity\User',
            'entity.update.post',
            function (Event $event) {
                $entity = $event->getTarget();
                $args = $event->getParam('LifecycleEventArgs');

                $eventEntity = new ActivityLogEvent;
                $eventEntity->setEvent($event->getName());
                $eventEntity->setResource(get_class($entity));
                $eventEntity->setResourceIdentifier($entity->getId());
                $changeset = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity);
                if (isset($changeset['passwordHash'])) {
                    // Record that the password changed, but never the hashes.
                    $changeset['passwordHash'] = ['[hidden]', '[hidden]'];
                }
                $eventEntity->setData([
                    'entity_changeset' => $changeset,
                ]);

                $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                $activityLog->logEvent($eventEntity);
            }
        );

        /*
         * Log API key operations.
         *
         * Note that API key operations are done entirely within the entity
         * manager.
         */
        $eventNames = [
            'entity.persist.post',
            'entity.remove.post',
        ];
        foreach ($eventNames as $eventName) {
            $sharedEventManager->attach(
                'Omeka\Entity\ApiKey',
                $eventName,
                function (Event $event) {
                    $entity = $event->getTarget();
                    $args = $event->getParam('LifecycleEventArgs');

                    $eventEntity = new ActivityLogEvent;
                    $eventEntity->setEvent($event->getName());
                    $eventEntity->setResource(get_class($entity));
                    $eventEntity->setResourceIdentifier($entity->getId());

                    $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                    $activityLog->logEvent($eventEntity);
                }
            );
        }

        $eventNames = [
            'entity.persist.post',
            'entity.update.post',
            'entity.remove.post',
        ];
        foreach ($eventNames as $eventName) {
            $sharedEventManager->attach(
                'Omeka\Entity\Module',
                $eventName,
                function (Event $event) {
                    $entity = $event->getTarget();
                    $args = $event->getParam('LifecycleEventArgs');

                    // Do not attempt to log after ActivityLog is uninstalled.
                    if ('entity.remove.post' === $event->getName() && 'ActivityLog' === $entity->getId()) {
                        return;
                    }

                    $eventEntity = new ActivityLogEvent;
                    $eventEntity->setEvent($event->getName());
                    $eventEntity->setResource(get_class($entity));
                    $eventEntity->setResourceIdentifier($entity->getId());
                    $eventEntity->setData([
                        'entity_changeset' => $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity),
                    ]);

                    $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                    $activityLog->logEvent($eventEntity);
                }
            );
        }

        /*
         * Log API adapter batch events.
         */
        $eventNames = [
            'api.batch_create.post',
            'api.batch_update.post',
            'api.batch_delete.post',
        ];
        foreach ($eventNames as $eventName) {
            $sharedEventManager->attach(
                '*',
                $eventName,
                function (Event $event) {
                    $adapter = $event->getTarget();
                    $request = $event->getParam('request');

                    $eventEntity = new ActivityLogEvent;
                    $eventEntity->setEvent($event->getName());
                    $eventEntity->setResource($request->getResource());
                    $eventEntity->setData([
                        'request_options' => $request->getOption(),
                        'request_content' => $adapter->preprocessBatchUpdate([], $request),
                        'request_ids' => $request->getIds(),
                    ]);

                    $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                    $activityLog->logEvent($eventEntity);
                }
            );
        }

        /**
         * Log setting events.
         *
         * Note that pre-4.2.0 versions of Omeka S did not have setting events,
         * so there was no way to log changes to settings.
         */
        $eventNames = [
            'setting.insert',
            'setting.update',
            'setting.delete',
        ];
        foreach ($eventNames as $eventName) {
            $sharedEventManager->attach(
                '*',
                $eventName,
                function (Event $event) {
                    $target = $event->getTarget();
                    $params = $event->getParams();

                    $eventEntity = new ActivityLogEvent;
                    $eventEntity->setEvent($event->getName());
                    $eventEntity->setResource($target->getTableName());
                    $eventEntity->setResourceIdentifier($params['id']);
                    $eventEntity->setData($params);

                    $activityLog = $this->getServiceLocator()->get('ActivityLog\ActivityLog');
                    $activityLog->logEvent($eventEntity);
                }
            );
        }

        /*
         * Add messages to user login event logs.
         */
        $sharedEventManager->attach(
            'user.login',
            'activity_log.event_messages',
            function (Event $event) {
                $view = $this->getServiceLocator()->get('ViewRenderer');
                $messages = $event->getParam('messages');
                $messages[] = $view->translate('Logged in');
                $event->setParam('messages', $messages);
            }
        );

        /*
         * Add messages to user logout event logs.
         */
        $sharedEventManager->attach(
            'user.logout',
            'activity_log.event_messages',
            function (Event $event) {
                $view = $this->getServiceLocator()->get('ViewRenderer');
                $messages = $event->getParam('messages');
                $messages[] = $view->translate('Logged out');
                $event->setParam('messages', $messages);
            }
        );

        /*
         * Add messages to API adapter event logs.
         */
        $eventIds = [
            'api.create.post',
            'api.update.post',
            'api.delete.post',
        ];
        foreach ($eventIds as $eventId) {
            $sharedEventManager->attach(
                $eventId,
                'activity_log.event_messages',
                function (Event $event) {
                    $view = $event->getTarget();
                    $loggedEvent = $event->getParam('loggedEvent');
                    $messages = $event->getParam('messages');
                    if ('api.create.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Created a "%s" resource'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('api.update.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Updated a "%s" resource'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('api.delete.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Deleted a "%s" resource'), $view->escapeHtml($loggedEvent->resource()));
                    }
                    $messages[] = $view->translate('Source: API');
                    $messages[] = sprintf($view->translate('ID: %s'), $view->escapeHtml($loggedEvent->resourceId()));
                    try {
                        $resource = $view->api()->searchOne($loggedEvent->resource(), ['id' => $loggedEvent->resourceId()])->getContent();
                    } catch (Exception $e) {
                        // The API does not support the resource. This is usually
                        // caused by an uninstalled or deactivated module.
                        $resource = null;
                    }
                    if ($resource) {
                        // Inject the service locator in the unusual event that
                        // the resource representation does not already have one.
                        $resource->setServiceLocator($this->getServiceLocator());
                        try {
                            $resourceUrl = $resource->url();
                        } catch (Exception $e) {
                            // Cannot resolve a resource URL.
                            $resourceUrl = null;
                        }
                        if ($resourceUrl) {
                            $messages[] = sprintf('<a href="%s">%s</a>', $view->escapeHtml($resourceUrl), $view->translate('View resource'));
                        } else {
                            $messages[] = sprintf('[%s]', $view->translate('Resource unviewable'));
                        }
                    } else {
                        $messages[] = sprintf('[%s]', $view->translate('Resource not found'));
                    }
                    $event->setParam('messages', $messages);
                }
            );
        }

        /*
         * Add messages to Doctrine lifecycle event logs.
         */
        $eventIds = [
            'entity.persist.post',
            'entity.update.post',
            'entity.remove.post',
        ];
        foreach ($eventIds as $eventId) {
            $sharedEventManager->attach(
                $eventId,
                'activity_log.event_messages',
                function (Event $event) {
                    $view = $this->getServiceLocator()->get('ViewRenderer');
                    $loggedEvent = $event->getParam('loggedEvent');
                    $messages = $event->getParam('messages');
                    if ('entity.persist.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Persisted a "%s" entity'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('entity.update.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Updated a "%s" entity'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('entity.remove.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Removed a "%s" entity'), $view->escapeHtml($loggedEvent->resource()));
                    }
                    $messages[] = $view->translate('Source: Doctrine');
                    $messages[] = sprintf($view->translate('ID: %s'), $view->escapeHtml($loggedEvent->resourceId()));
                    // Add message for media entities.
                    if ('Omeka\Entity\Media' === $loggedEvent->resource()) {
                        $resource = $view->api()->searchOne('media', ['id' => $loggedEvent->resourceId()])->getContent();
                        if ($resource) {
                            $messages[] = sprintf('<a href="%s">%s</a>', $view->escapeHtml($resource->url()), $view->translate('View resource'));
                        } else {
                            $messages[] = sprintf('[%s]', $view->translate('Resource not found'));
                        }
                    }
                    $event->setParam('messages', $messages);
                }
            );
        }

        /*
         * Add messages to API adapter batch event logs.
         */
        $eventIds = [
            'api.batch_create.post',
            'api.batch_update.post',
            'api.batch_delete.post',
        ];
        foreach ($eventIds as $eventId) {
            $sharedEventManager->attach(
                $eventId,
                'activity_log.event_messages',
                function (Event $event) {
                    $view = $this->getServiceLocator()->get('ViewRenderer');
                    $loggedEvent = $event->getParam('loggedEvent');
                    $messages = $event->getParam('messages');
                    if ('api.batch_create.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Batch created "%s" resources'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('api.batch_update.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Batch updated "%s" resources'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('api.batch_delete.post' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Batch deleted "%s" resources'), $view->escapeHtml($loggedEvent->resource()));
                    }
                    $messages[] = $view->translate('Source: API');
                    $event->setParam('messages', $messages);
                }
            );
        }

        /*
         * Add messages to setting event logs.
         */
        $eventIds = [
            'setting.insert',
            'setting.update',
            'setting.delete',
        ];
        foreach ($eventIds as $eventId) {
            $sharedEventManager->attach(
                $eventId,
                'activity_log.event_messages',
                function (Event $event) {
                    $view = $event->getTarget();
                    $loggedEvent = $event->getParam('loggedEvent');
                    $messages = $event->getParam('messages');
                    if ('setting.insert' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Inserted a "%s" setting'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('setting.update' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Updated a "%s" setting'), $view->escapeHtml($loggedEvent->resource()));
                    } elseif ('setting.delete' === $loggedEvent->event()) {
                        $messages[] = sprintf($view->translate('Deleted a "%s" setting'), $view->escapeHtml($loggedEvent->resource()));
                    }
                    $messages[] = $view->translate('Source: Connection');
                    $messages[] = sprintf($view->translate('ID: %s'), $view->escapeHtml($loggedEvent->resourceId()));
                    $event->setParam('messages', $messages);
                }
            );
        }
    }
}
